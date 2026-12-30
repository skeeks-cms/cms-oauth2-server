<?php

namespace skeeks\cms\oauth2\controllers;

use skeeks\cms\base\Controller;
use skeeks\cms\oauth2\models\CmsOauthAuthorizationCode;
use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\Oauth2ServerComponent;
use skeeks\cms\oauth2\services\OauthClientService;
use skeeks\cms\oauth2\services\OauthConsentService;
use skeeks\cms\oauth2\services\OauthOwnAppService;
use skeeks\cms\oauth2\services\OauthScopeDescriber;
use skeeks\cms\oauth2\services\OauthTokenService;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\helpers\Json;
use yii\helpers\Url;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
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
                // A guest signs in and comes back to the consent screen with the same request,
                // also when the session ended between the screen and its button.
                'denyCallback' => function () {
                    $user = Yii::$app->user;
                    if (!$user->isGuest) {
                        throw new ForbiddenHttpException('Access denied.');
                    }
                    if ($this->modalFlow()) {
                        $this->modalLogin();
                        return;
                    }
                    $user->setReturnUrl(Yii::$app->request->url);
                    // `for=app` asks the sign-in page to keep that address and to leave the site's header and footer
                    // out: an application opens it in a small window. A page that does not know the word ignores it.
                    if (is_array($user->loginUrl)) {
                        $user->loginUrl['for'] = 'app';
                    }
                    return $user->loginRequired();
                },
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['register' => ['post'], 'token' => ['post'], 'authorize' => ['get', 'post']],
            ],
        ];
    }

    public function beforeAction($action)
    {
        // The machine endpoints (register, token) are called without a browser session;
        // the consent screen is a browser form and is confirmed only with a CSRF token.
        $this->enableCsrfValidation = $action->id === 'authorize';
        return parent::beforeAction($action);
    }

    public function actionAuthorizationServer($path = null)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $grantTypes = ['authorization_code'];
        if ($this->server()->supportsRefreshTokens()) { $grantTypes[] = 'refresh_token'; }
        return [
            'issuer' => $this->server()->getIssuer(),
            'authorization_endpoint' => Url::to(['/cms/oauth/authorize'], true),
            'token_endpoint' => Url::to(['/cms/oauth/token'], true),
            'registration_endpoint' => Url::to(['/cms/oauth/register'], true),
            'response_types_supported' => ['code'],
            'grant_types_supported' => $grantTypes,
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
        $clients = $this->clientService();
        $ip = Yii::$app->request->userIP;
        $clients->assertRegistrationAllowed($ip);
        $clients->cleanupUnused();

        $payload = $this->getJsonPayload();
        $redirectUris = array_values(array_filter((array)($payload['redirect_uris'] ?? [])));
        if (!$redirectUris) {
            throw new BadRequestHttpException('redirect_uris is required.');
        }
        if (count($redirectUris) > OauthClientService::REDIRECT_URIS_MAX) {
            throw new BadRequestHttpException('Too many redirect_uris.');
        }
        foreach ($redirectUris as $redirectUri) {
            if (!$clients->isAllowedRedirectUri($redirectUri)) {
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
            'client_id' => OauthClientService::DYNAMIC_ID_PREFIX.Yii::$app->security->generateRandomString(32),
            'secret_hash' => password_hash($secret, PASSWORD_DEFAULT),
            // The name is whatever the client says about itself: stored as one bounded line of text.
            'name' => $clients->normalizeName($payload['client_name'] ?? '') ?: 'OAuth Client',
            'redirect_uris' => Json::encode($redirectUris),
            'scopes' => Json::encode($scopes),
            'scope_mode' => $hasExplicitScope ? CmsOauthClient::SCOPE_MODE_FIXED : CmsOauthClient::SCOPE_MODE_DYNAMIC,
            'is_active' => 1,
        ]);
        if ($ip && $client->hasAttribute('registered_ip')) {
            $client->setAttribute('registered_ip', mb_substr((string)$ip, 0, 45));
        }
        if (!$client->save()) {
            throw new BadRequestHttpException('Failed to register OAuth client: '.$this->errors($client));
        }
        Yii::$app->response->statusCode = 201;
        $grantTypes = ['authorization_code'];
        if ($this->server()->supportsRefreshTokens()) { $grantTypes[] = 'refresh_token'; }
        return [
            'client_id' => $client->client_id, 'client_secret' => $secret,
            'client_id_issued_at' => time(), 'client_secret_expires_at' => 0,
            'client_name' => $client->name,
            'redirect_uris' => $redirectUris, 'grant_types' => $grantTypes,
            'response_types' => ['code'], 'scope' => implode(' ', $scopes),
            'token_endpoint_auth_method' => 'client_secret_basic',
        ];
    }

    /**
     * The consent screen and its decision.
     *
     * GET never issues a code for a new consent: it validates the request and
     * shows who asks, where the key goes and what is asked. The code is issued
     * by the POST of the "allow" button, from the signed request of that screen
     * and with a CSRF token. A consent remembered for the same client on the
     * user's computer is the only case answered without the screen.
     */
    public function actionAuthorize()
    {
        $this->sendConsentHeaders();
        $this->denyImpersonatedLogin();
        $request = Yii::$app->request;
        $userId = (int)Yii::$app->user->id;
        $consents = $this->consentService();

        if ($request->isPost) {
            $signed = $consents->read($request->post('consent_request'), $userId);
            if ($signed === null) {
                throw new BadRequestHttpException('The consent request is invalid. Start the authorization again from the application.');
            }
            $authorization = $signed['request'];
            // The address of the form repeats the request that was shown; it must still be that request.
            foreach ($this->readAuthorizationQuery() as $name => $value) {
                if ($value !== null && $this->comparable($name, $value) !== $this->comparable($name, $authorization[$name === 'scope' ? 'scopes' : $name])) {
                    throw new BadRequestHttpException('The consent request does not match the authorization request.');
                }
            }
            list($client, $authorization) = $this->validateAuthorization($authorization);
            if ($this->modalFlow()) {
                $this->modalParent($client, $authorization);
            }
            if ($signed['expired']) {
                return $this->renderConsent($client, $authorization, 'Страница была открыта слишком долго. Проверьте запрос и подтвердите ещё раз.');
            }
            if ((string)$request->post('decision') === 'switch') {
                return $this->switchAccount($authorization);
            }
            if ((string)$request->post('decision') !== 'allow') {
                return $this->redirect($this->appendQuery($authorization['redirect_uri'], array_filter([
                    'error' => 'access_denied',
                    'error_description' => 'The user denied the request.',
                    'state' => $authorization['state'],
                ], function ($value) { return $value !== null; })), 303);
            }
            $consents->remember($userId, $client, $authorization);
            return $this->issueCode($client, $authorization, 303);
        }

        list($client, $authorization) = $this->validatedQuery();
        if ($consents->isRemembered($userId, $client, $authorization)) {
            return $this->issueCode($client, $authorization, 302);
        }
        return $this->renderConsent($client, $authorization);
    }

    protected function modalFlow(): ?string
    {
        return Yii::$app->getBehavior('oauthModal')->flow ?? null;
    }

    protected function modalParent($client, $authorization): string
    {
        $origin = $this->ownAppService()->modalOrigin($client, $authorization);
        if (!$origin) {
            throw new ForbiddenHttpException();
        }
        return $origin;
    }

    /** A guest sees the same guarded CMS widget, with no site layout or analytics. */
    protected function modalLogin(): void
    {
        $this->sendConsentHeaders();
        $request = Yii::$app->request;
        if (!$request->isGet) {
            throw new ForbiddenHttpException();
        }
        list($client, $authorization) = $this->validatedQuery();
        $parent = $this->modalParent($client, $authorization);
        $session = Yii::$app->session;
        if ($request->headers->get('X-Skeeks-Probe') === '1') {
            Yii::$app->response->format = Response::FORMAT_JSON;
            Yii::$app->response->content = Json::encode(['ready' => $session->get('modalFlow') === $this->modalFlow()]);
            return;
        }
        $session->set('modalFlow', $this->modalFlow());
        Yii::$app->user->setReturnUrl($request->url);
        $response = Yii::$app->response;
        $response->headers->set('Content-Security-Policy', "frame-ancestors $parent; base-uri 'none'; form-action 'self'; connect-src 'self'; script-src 'self' 'unsafe-inline'");
        $response->content = $this->renderPartial('@skeeks/cms/oauth2/views/oauth/login', [
            'flow' => $this->modalFlow(), 'parent' => $parent,
            'dark' => $request->get('theme') === 'dark',
        ]);
    }

    protected function validatedQuery(): array
    {
        $request = Yii::$app->request;
        $query = $this->readAuthorizationQuery();
        if ($request->get('response_type') !== 'code') {
            throw new BadRequestHttpException('Only response_type=code is supported.');
        }
        if ((string)$request->get('code_challenge_method', 'S256') !== 'S256') {
            throw new BadRequestHttpException('PKCE code_challenge with S256 is required.');
        }
        return $this->validateAuthorization([
            'client_id' => $query['client_id'],
            'redirect_uri' => $query['redirect_uri'],
            'resource' => $query['resource'],
            'scopes' => $query['scope'] === null ? null : $this->server()->normalizeScopes($query['scope']),
            'code_challenge' => $query['code_challenge'],
            'state' => $query['state'],
        ]);
    }

    public function actionToken()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        Yii::$app->response->headers->set('Pragma', 'no-cache');
        $grantType = (string)Yii::$app->request->post('grant_type');
        $supportedGrantTypes = ['authorization_code'];
        if ($this->server()->supportsRefreshTokens()) { $supportedGrantTypes[] = 'refresh_token'; }
        if (!in_array($grantType, $supportedGrantTypes, true)) {
            throw new BadRequestHttpException('Unsupported grant_type.');
        }
        $clientId = Yii::$app->request->post('client_id');
        $clientSecret = Yii::$app->request->post('client_secret');
        $this->readBasicCredentials($clientId, $clientSecret);
        $client = CmsOauthClient::findActiveByClientId($clientId);
        if (!$client || !$client->validateSecret($clientSecret)) {
            throw new UnauthorizedHttpException('Invalid OAuth client credentials.');
        }

        if ($grantType === 'refresh_token') {
            $refreshToken = (string)Yii::$app->request->post('refresh_token');
            if ($refreshToken === '') {
                throw new BadRequestHttpException('refresh_token is required.');
            }
            return $this->tokenService()->refresh($client, $refreshToken);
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

        return $this->tokenService()->exchangeAuthorizationCode($client, $authCode, $resource);
    }

    /**
     * Checks an authorization request against the client and the server, at the
     * screen and again at its confirmation (a client may be switched off meanwhile).
     *
     * @return array `[CmsOauthClient, canonical request]`
     */
    protected function validateAuthorization(array $authorization): array
    {
        $client = CmsOauthClient::findActiveByClientId((string)($authorization['client_id'] ?? ''));
        if (!$client) {
            throw new BadRequestHttpException('Unknown OAuth client.');
        }
        // Redirect URIs are fixed at registration and compared as exact strings.
        $redirectUris = $client->getRedirectUris();
        $redirectUri = (string)($authorization['redirect_uri'] ?? '') ?: (string)reset($redirectUris);
        if ($redirectUri === '' || !$client->allowsRedirectUri($redirectUri) || !$this->clientService()->isAllowedRedirectUri($redirectUri)) {
            throw new BadRequestHttpException('Invalid redirect_uri.');
        }
        try {
            $resourceConfig = $this->server()->getResource($authorization['resource'] ?? null);
        } catch (\Exception $e) {
            throw new BadRequestHttpException($e->getMessage());
        }
        $scopes = $this->server()->normalizeScopes(($authorization['scopes'] ?? null) ?: $resourceConfig['scopes']);
        if (!$scopes || !$client->allowsScopes($scopes, $this->server()->getScopesSupported()) || !$this->server()->validateScopes($scopes, $resourceConfig['scopes'])) {
            throw new BadRequestHttpException('Invalid scope for this client or resource.');
        }
        $challenge = (string)($authorization['code_challenge'] ?? '');
        if (!preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $challenge)) {
            throw new BadRequestHttpException('PKCE code_challenge with S256 is required.');
        }
        $state = $authorization['state'] ?? null;
        if ($state !== null && strlen((string)$state) > 2000) {
            throw new BadRequestHttpException('Invalid state.');
        }
        return [$client, $this->consentService()->normalizeRequest([
            'client_id' => $client->client_id,
            'redirect_uri' => $redirectUri,
            'resource' => $resourceConfig['uri'],
            'scopes' => $scopes,
            'code_challenge' => $challenge,
            'state' => $state,
        ])];
    }

    protected function issueCode(CmsOauthClient $client, array $authorization, int $statusCode)
    {
        $plainCode = Yii::$app->security->generateRandomString(64);
        $code = new CmsOauthAuthorizationCode([
            'created_at' => time(), 'client_id' => $client->id, 'cms_user_id' => Yii::$app->user->id,
            'code_hash' => CmsOauthAuthorizationCode::hashCode($plainCode), 'redirect_uri' => $authorization['redirect_uri'],
            'scopes' => Json::encode($authorization['scopes']), 'resource' => $authorization['resource'],
            'code_challenge' => $authorization['code_challenge'], 'code_challenge_method' => 'S256',
            'expires_at' => time() + $this->server()->authorizationCodeLifetime,
        ]);
        if (!$code->save()) {
            throw new BadRequestHttpException('Failed to create authorization code: '.$this->errors($code));
        }
        $params = ['code' => $plainCode];
        if ($authorization['state'] !== null) { $params['state'] = $authorization['state']; }
        return $this->redirect($this->appendQuery($authorization['redirect_uri'], $params), $statusCode);
    }

    /**
     * "Sign in as another person": ends this login and sends the browser to the
     * sign-in page; after it the person returns to the same authorization
     * request, which is checked from the start for the new account.
     *
     * It is a decision of the screen, so it comes only by POST with CSRF and the
     * signed request of the person who saw it: a link cannot sign anybody out.
     * The return address is built here from that signed request, never taken
     * from the browser.
     */
    protected function switchAccount(array $authorization)
    {
        $user = Yii::$app->user;
        $user->logout();
        if (!$user->isGuest) {
            throw new ForbiddenHttpException('Не удалось выйти из учётной записи.');
        }
        if ($this->modalFlow()) {
            return $this->redirect(Yii::$app->request->url, 303);
        }
        $user->setReturnUrl(Url::to(['/cms/oauth/authorize',
            'response_type' => 'code',
            'client_id' => $authorization['client_id'],
            'redirect_uri' => $authorization['redirect_uri'],
            'resource' => $authorization['resource'],
            'scope' => implode(' ', $authorization['scopes']),
            'code_challenge' => $authorization['code_challenge'],
            'code_challenge_method' => 'S256',
        ] + ($authorization['state'] !== null ? ['state' => $authorization['state']] : [])));
        $loginUrl = $user->loginUrl;
        if (is_array($loginUrl)) {
            $loginUrl['for'] = 'app';
        }
        // The response's own redirect, as User::loginRequired() does: a route in an array is taken from the root, not from this module.
        return Yii::$app->response->redirect($loginUrl, 303);
    }

    protected function ownAppService(): OauthOwnAppService { return new OauthOwnAppService(['server' => $this->server()]); }

    protected function renderConsent(CmsOauthClient $client, array $authorization, ?string $notice = null)
    {
        $server = $this->server();
        $describer = new OauthScopeDescriber($server->getScopeLabels());
        $nonce = Yii::$app->security->generateRandomString(24);
        $parent = $this->modalFlow() ? $this->modalParent($client, $authorization) : "'none'";
        Yii::$app->response->headers->set('Content-Security-Policy',
            "default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; base-uri 'none'; frame-ancestors $parent");
        $site = Yii::$app->has('skeeks') && Yii::$app->skeeks->site ? Yii::$app->skeeks->site : null;
        $html = $this->renderPartial('@skeeks/cms/oauth2/views/oauth/consent', [
            'nonce' => $nonce,
            'notice' => $notice,
            'clientName' => $this->clientService()->normalizeName($client->name, 60) ?: 'Без названия',
            'target' => $this->clientService()->describeRedirectUri($authorization['redirect_uri']),
            'siteHost' => (string)Yii::$app->request->hostName,
            'siteName' => $site ? (string)$site->name : '',
            'user' => Yii::$app->user->identity,
            'scopeGroups' => $describer->describe($authorization['scopes']),
            'scopeSummary' => $describer->summary($authorization['scopes']),
            'scopeCount' => count($authorization['scopes']),
            'idleDays' => $server->supportsRefreshTokens()
                ? (int)ceil($server->refreshTokenLifetime / 86400)
                : (int)ceil($server->tokenLifetime / 86400),
            'renewable' => $server->supportsRefreshTokens(),
            'remembers' => $this->consentService()->canRemember($authorization),
            // The short screen of an application the configuration declares as the installation's own; null — the strict screen.
            'ownApp' => $this->ownAppService()->match($client, $authorization, (string)Yii::$app->request->hostName),
            'consentRequest' => $this->consentService()->sign($authorization, (int)Yii::$app->user->id),
            'flow' => $this->modalFlow(), 'parentOrigin' => $parent,
            'formAction' => Yii::$app->request->url,
        ]);
        // The page is the response content, not data: response handlers of the site that
        // append counters and other markup to HTML data (cms-seo) leave it alone.
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_HTML;
        $response->data = null;
        $response->content = $html;
        return $response;
    }

    /** The authorization request as the query string gives it; null for an absent parameter. */
    protected function readAuthorizationQuery(): array
    {
        $result = [];
        foreach (['client_id', 'redirect_uri', 'resource', 'scope', 'code_challenge', 'state'] as $name) {
            $value = Yii::$app->request->get($name);
            $result[$name] = is_string($value) && ($value !== '' || $name === 'state') ? $value : null;
        }
        return $result;
    }

    protected function comparable(string $name, $value)
    {
        if ($name === 'scope') {
            $scopes = is_array($value) ? $value : $this->server()->normalizeScopes($value);
            sort($scopes, SORT_STRING);
            return implode(' ', $scopes);
        }
        return $name === 'resource' ? rtrim((string)$value, '/') : (string)$value;
    }

    protected function sendConsentHeaders(): void
    {
        $headers = Yii::$app->response->headers;
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $headers->set('Cache-Control', 'no-store');
        $headers->set('Pragma', 'no-cache');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Robots-Tag', 'noindex, nofollow');
    }

    /**
     * A login on behalf of a user («Войти как пользователь») never gives an
     * application access: the token would outlive that login. skeeks/cms denies
     * this route by itself; the check here does not depend on its route list.
     */
    protected function denyImpersonatedLogin(): void
    {
        $impersonation = Yii::$app->has('impersonation') ? Yii::$app->get('impersonation') : null;
        if ($impersonation && method_exists($impersonation, 'isActive') && $impersonation->isActive()) {
            throw new ForbiddenHttpException('Это действие недоступно при входе от имени пользователя.');
        }
    }

    protected function consentService(): OauthConsentService { return new OauthConsentService(['server' => $this->server()]); }
    protected function clientService(): OauthClientService { return new OauthClientService(['server' => $this->server()]); }
    protected function server(): Oauth2ServerComponent { return Yii::$app->get('oauth2Server'); }
    protected function tokenService(): OauthTokenService { return new OauthTokenService(['server' => $this->server()]); }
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
}
