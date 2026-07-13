<?php

namespace skeeks\cms\oauth2\controllers;

use skeeks\cms\base\Controller;
use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthAuthorizationCode;
use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\Oauth2ServerComponent;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\helpers\Json;
use yii\helpers\Url;
use yii\web\BadRequestHttpException;
use yii\web\Response;
use yii\web\UnauthorizedHttpException;

class OauthController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors()
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'only' => ['authorize'],
                'rules' => [['actions' => ['authorize'], 'allow' => true, 'roles' => ['@']]],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['register' => ['post'], 'token' => ['post']],
            ],
        ];
    }

    public function actionAuthorizationServer($path = null)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        return [
            'issuer' => $this->server()->getIssuer(),
            'authorization_endpoint' => Url::to(['/cms/oauth/authorize'], true),
            'token_endpoint' => Url::to(['/cms/oauth/token'], true),
            'registration_endpoint' => Url::to(['/cms/oauth/register'], true),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => $this->server()->getScopesSupported(),
        ];
    }

    public function actionProtectedResource($path = null, $resource = null)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        if (!$resource && $path) { $resource = rtrim(Yii::$app->request->hostInfo, '/').'/'.ltrim($path, '/'); }
        try {
            $config = $this->server()->getResource($resource);
        } catch (\Exception $e) {
            throw new BadRequestHttpException($e->getMessage());
        }
        return [
            'resource' => $config['uri'],
            'authorization_servers' => [$this->server()->getIssuer()],
            'scopes_supported' => $config['scopes'],
        ];
    }

    public function actionRegister()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        Yii::$app->response->statusCode = 201;
        $payload = $this->getJsonPayload();
        $redirectUris = array_values(array_filter((array)($payload['redirect_uris'] ?? [])));
        if (!$redirectUris) {
            throw new BadRequestHttpException('redirect_uris is required.');
        }
        foreach ($redirectUris as $redirectUri) {
            if (!$this->isAllowedRedirectUri($redirectUri)) {
                throw new BadRequestHttpException('Invalid redirect_uri.');
            }
        }

        $hasExplicitScope = array_key_exists('scope', $payload);
        $scopes = $this->server()->normalizeScopes($hasExplicitScope ? $payload['scope'] : $this->server()->getScopesSupported());
        if (!$this->server()->validateScopes($scopes)) {
            throw new BadRequestHttpException('Invalid scope.');
        }

        $secret = Yii::$app->security->generateRandomString(48);
        $client = new CmsOauthClient([
            'created_at' => time(), 'updated_at' => time(),
            'client_id' => 'oauth_'.Yii::$app->security->generateRandomString(32),
            'secret_hash' => password_hash($secret, PASSWORD_DEFAULT),
            'name' => (string)($payload['client_name'] ?? 'OAuth Client'),
            'redirect_uris' => Json::encode($redirectUris),
            'scopes' => Json::encode($scopes),
            'scope_mode' => $hasExplicitScope ? CmsOauthClient::SCOPE_MODE_FIXED : CmsOauthClient::SCOPE_MODE_DYNAMIC,
            'is_active' => 1,
        ]);
        if (!$client->save()) {
            throw new BadRequestHttpException('Failed to register OAuth client: '.$this->errors($client));
        }
        return [
            'client_id' => $client->client_id, 'client_secret' => $secret,
            'client_id_issued_at' => time(), 'client_secret_expires_at' => 0,
            'redirect_uris' => $redirectUris, 'grant_types' => ['authorization_code'],
            'response_types' => ['code'], 'scope' => implode(' ', $scopes),
            'token_endpoint_auth_method' => 'client_secret_basic',
        ];
    }

    public function actionAuthorize($response_type, $client_id, $redirect_uri = null, $scope = '', $state = null, $code_challenge = null, $code_challenge_method = 'S256', $resource = null)
    {
        if ($response_type !== 'code') {
            throw new BadRequestHttpException('Only response_type=code is supported.');
        }
        $client = CmsOauthClient::findActiveByClientId($client_id);
        if (!$client) {
            throw new BadRequestHttpException('Unknown OAuth client.');
        }
        $redirectUris = $client->getRedirectUris();
        $redirectUri = $redirect_uri ?: reset($redirectUris);
        if (!$redirectUri || !$client->allowsRedirectUri($redirectUri) || !$this->isAllowedRedirectUri($redirectUri)) {
            throw new BadRequestHttpException('Invalid redirect_uri.');
        }
        try {
            $resourceConfig = $this->server()->getResource($resource);
        } catch (\Exception $e) {
            throw new BadRequestHttpException($e->getMessage());
        }
        $scopes = $this->server()->normalizeScopes($scope ?: $resourceConfig['scopes']);
        if (!$client->allowsScopes($scopes, $this->server()->getScopesSupported()) || !$this->server()->validateScopes($scopes, $resourceConfig['scopes'])) {
            throw new BadRequestHttpException('Invalid scope for this client or resource.');
        }
        if (!$code_challenge || $code_challenge_method !== 'S256') {
            throw new BadRequestHttpException('PKCE code_challenge with S256 is required.');
        }

        $plainCode = Yii::$app->security->generateRandomString(64);
        $code = new CmsOauthAuthorizationCode([
            'created_at' => time(), 'client_id' => $client->id, 'cms_user_id' => Yii::$app->user->id,
            'code_hash' => CmsOauthAuthorizationCode::hashCode($plainCode), 'redirect_uri' => $redirectUri,
            'scopes' => Json::encode($scopes), 'resource' => $resourceConfig['uri'],
            'code_challenge' => $code_challenge, 'code_challenge_method' => 'S256',
            'expires_at' => time() + $this->server()->authorizationCodeLifetime,
        ]);
        if (!$code->save()) {
            throw new BadRequestHttpException('Failed to create authorization code: '.$this->errors($code));
        }
        $params = ['code' => $plainCode];
        if ($state !== null) { $params['state'] = $state; }
        return $this->redirect($this->appendQuery($redirectUri, $params));
    }

    public function actionToken()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        if (Yii::$app->request->post('grant_type') !== 'authorization_code') {
            throw new BadRequestHttpException('Only grant_type=authorization_code is supported.');
        }
        $clientId = Yii::$app->request->post('client_id');
        $clientSecret = Yii::$app->request->post('client_secret');
        $this->readBasicCredentials($clientId, $clientSecret);
        $client = CmsOauthClient::findActiveByClientId($clientId);
        if (!$client || !$client->validateSecret($clientSecret)) {
            throw new UnauthorizedHttpException('Invalid OAuth client credentials.');
        }
        $authCode = CmsOauthAuthorizationCode::findActiveByCode(Yii::$app->request->post('code'));
        if (!$authCode || (int)$authCode->client_id !== (int)$client->id) {
            throw new BadRequestHttpException('Invalid authorization code.');
        }
        $redirectUri = Yii::$app->request->post('redirect_uri');
        if ($redirectUri && $redirectUri !== $authCode->redirect_uri) {
            throw new BadRequestHttpException('Invalid redirect_uri.');
        }
        $resource = $this->server()->normalizeResource(Yii::$app->request->post('resource') ?: $authCode->resource);
        if ($resource !== $this->server()->normalizeResource($authCode->resource)) {
            throw new BadRequestHttpException('Invalid resource.');
        }
        $verifier = (string)Yii::$app->request->post('code_verifier');
        if (!preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier) || $this->base64UrlEncode(hash('sha256', $verifier, true)) !== $authCode->code_challenge) {
            throw new BadRequestHttpException('Invalid code_verifier.');
        }

        $plainToken = Yii::$app->security->generateRandomString(64);
        $expiresIn = (int)$this->server()->tokenLifetime;
        $token = new CmsOauthAccessToken([
            'created_at' => time(), 'client_id' => $client->id, 'cms_user_id' => $authCode->cms_user_id,
            'token_hash' => CmsOauthAccessToken::hashToken($plainToken), 'scopes' => $authCode->scopes,
            'resource' => $resource, 'expires_at' => time() + $expiresIn,
        ]);
        $transaction = CmsOauthAuthorizationCode::getDb()->beginTransaction();
        try {
            $consumed = CmsOauthAuthorizationCode::updateAll(['used_at' => time()], ['id' => $authCode->id, 'used_at' => null]);
            if ($consumed !== 1) { throw new BadRequestHttpException('Authorization code has already been used.'); }
            if (!$token->save()) { throw new BadRequestHttpException('Failed to create access token: '.$this->errors($token)); }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        return ['access_token' => $plainToken, 'token_type' => 'Bearer', 'expires_in' => $expiresIn, 'scope' => implode(' ', Json::decode($authCode->scopes))];
    }

    protected function server(): Oauth2ServerComponent { return Yii::$app->get('oauth2Server'); }
    protected function getJsonPayload(): array
    {
        $payload = Yii::$app->request->bodyParams ?: Yii::$app->request->post();
        if (!$payload && Yii::$app->request->rawBody) { $payload = Json::decode(Yii::$app->request->rawBody); }
        return (array)$payload;
    }
    protected function base64UrlEncode(string $value): string { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); }
    protected function appendQuery($url, array $params) { return $url.(strpos($url, '?') === false ? '?' : '&').http_build_query($params); }
    protected function errors($model): string { return implode('; ', array_map(function ($errors) { return implode(', ', $errors); }, $model->getErrors())); }

    protected function readBasicCredentials(&$clientId, &$clientSecret)
    {
        $header = Yii::$app->request->headers->get('Authorization');
        if (!$header || stripos($header, 'Basic ') !== 0) { return; }
        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded !== false && strpos($decoded, ':') !== false) { list($clientId, $clientSecret) = explode(':', $decoded, 2); }
    }

    protected function isAllowedRedirectUri($uri): bool
    {
        $parts = parse_url((string)$uri);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) { return false; }
        return $parts['scheme'] === 'https' || ($parts['scheme'] === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost'], true));
    }
}
