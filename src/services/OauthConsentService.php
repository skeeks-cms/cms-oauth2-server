<?php

namespace skeeks\cms\oauth2\services;

use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\models\CmsOauthConsent;
use skeeks\cms\oauth2\Oauth2ServerComponent;
use Yii;
use yii\base\BaseObject;
use yii\base\InvalidConfigException;
use yii\helpers\Json;

/**
 * The consent of a user to give an application access on their behalf.
 *
 * - The consent screen carries the authorization request as a signed value
 *   bound to the user who saw it; the code is issued only from that value, so
 *   what is confirmed is exactly what was shown.
 * - A given consent is remembered only for a client on the user's own computer
 *   (loopback redirect URI), for the same redirect URI and resource and not
 *   wider scopes. A client that returns to a web address always asks again.
 *
 * AGENTS.md, "Consent".
 */
class OauthConsentService extends BaseObject
{
    const REQUEST_VERSION = 1;

    /** @var Oauth2ServerComponent */
    public $server;

    /** @var string|null overrides the key derived from the application (isolated tests) */
    public $signingKey;

    /**
     * The canonical form of an authorization request: what is shown, signed,
     * compared and remembered.
     */
    public function normalizeRequest(array $request): array
    {
        $scopes = array_values(array_unique(array_map('strval', (array)($request['scopes'] ?? []))));
        sort($scopes, SORT_STRING);
        return [
            'client_id'      => (string)($request['client_id'] ?? ''),
            'redirect_uri'   => (string)($request['redirect_uri'] ?? ''),
            'resource'       => rtrim((string)($request['resource'] ?? ''), '/'),
            'scopes'         => $scopes,
            'code_challenge' => (string)($request['code_challenge'] ?? ''),
            'state'          => isset($request['state']) ? (string)$request['state'] : null,
        ];
    }

    public function sign(array $request, int $userId): string
    {
        $payload = $this->encode(Json::encode([
            'v'   => self::REQUEST_VERSION,
            'uid' => $userId,
            'iat' => time(),
            'req' => $this->normalizeRequest($request),
        ]));
        return $payload.'.'.$this->mac($payload);
    }

    /**
     * @return array|null `['request' => [...], 'expired' => bool]`; null when the
     * value is not ours, was changed or belongs to another user.
     */
    public function read($token, int $userId): ?array
    {
        $parts = explode('.', (string)$token);
        if (count($parts) !== 2 || $parts[0] === '' || !hash_equals($this->mac($parts[0]), $parts[1])) {
            return null;
        }
        try {
            $data = Json::decode($this->decode($parts[0]));
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($data) || (int)($data['v'] ?? 0) !== self::REQUEST_VERSION
            || (int)($data['uid'] ?? 0) !== $userId || $userId <= 0 || !is_array($data['req'] ?? null)) {
            return null;
        }
        $issuedAt = (int)($data['iat'] ?? 0);
        return [
            'request' => $this->normalizeRequest($data['req']),
            'expired' => $issuedAt > time() + 60 || $issuedAt + (int)$this->server->consentRequestLifetime < time(),
        ];
    }

    /** A redirect URI of an application on the user's own computer. */
    public function isLoopbackUri($uri): bool
    {
        $parts = parse_url((string)$uri);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'http'
            && in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost'], true);
    }

    public function canRemember(array $request): bool
    {
        return $this->server->supportsConsentMemory() && $this->isLoopbackUri($request['redirect_uri'] ?? '');
    }

    public function isRemembered(int $userId, CmsOauthClient $client, array $request): bool
    {
        $request = $this->normalizeRequest($request);
        if ($userId <= 0 || !$this->canRemember($request)) {
            return false;
        }
        $consent = $this->find($userId, (int)$client->id, $request['resource']);
        if (!$consent || (int)$consent->expires_at <= time()) {
            return false;
        }
        return (string)$consent->redirect_uri === $request['redirect_uri']
            && rtrim((string)$consent->resource, '/') === $request['resource']
            && $request['scopes'] && !array_diff($request['scopes'], $consent->getScopes());
    }

    public function remember(int $userId, CmsOauthClient $client, array $request): void
    {
        $request = $this->normalizeRequest($request);
        if ($userId <= 0 || !$this->canRemember($request)) {
            return;
        }
        $now = time();
        $consent = $this->find($userId, (int)$client->id, $request['resource']) ?: new CmsOauthConsent([
            'created_at' => $now,
            'client_id' => (int)$client->id,
            'cms_user_id' => $userId,
            'resource_hash' => CmsOauthConsent::hashResource($request['resource']),
        ]);
        // The remembered consent is exactly the last confirmed one: confirming
        // narrower scopes or another redirect URI replaces the earlier consent.
        $consent->updated_at = $now;
        $consent->resource = $request['resource'];
        $consent->redirect_uri = $request['redirect_uri'];
        $consent->scopes = Json::encode($request['scopes']);
        $consent->expires_at = $now + (int)$this->server->consentLifetime;
        try {
            $consent->save();
        } catch (\Throwable $e) {
            // Remembering is a convenience: a failure only means the screen is shown again.
            Yii::warning('OAuth consent was not remembered: '.$e->getMessage(), __METHOD__);
        }
    }

    /** Forgets consents of a user: of one client, or all of them. */
    public function forget(int $userId, ?int $clientId = null): int
    {
        if (!$this->server->supportsConsentMemory()) {
            return 0;
        }
        $where = ['cms_user_id' => $userId];
        if ($clientId !== null) {
            $where['client_id'] = $clientId;
        }
        return CmsOauthConsent::deleteAll($where);
    }

    protected function find(int $userId, int $clientId, string $resource): ?CmsOauthConsent
    {
        return CmsOauthConsent::find()->andWhere([
            'cms_user_id' => $userId,
            'client_id' => $clientId,
            'resource_hash' => CmsOauthConsent::hashResource($resource),
        ])->one();
    }

    protected function mac(string $payload): string
    {
        return $this->encode(hash_hmac('sha256', $payload, $this->key(), true));
    }

    protected function key(): string
    {
        $key = (string)$this->signingKey;
        if ($key === '' && Yii::$app->has('request') && Yii::$app->request instanceof \yii\web\Request) {
            $key = (string)Yii::$app->request->cookieValidationKey;
        }
        if ($key === '') {
            // No secret of the installation — no consent screen: never sign with a guessable key.
            throw new InvalidConfigException('OAuth consent needs request.cookieValidationKey.');
        }
        return hash('sha256', 'skeeks/cms-oauth2-server consent|'.$key, true);
    }

    protected function encode(string $value): string { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); }
    protected function decode(string $value): string { return (string)base64_decode(strtr($value, '-_', '+/'), true); }
}
