<?php

namespace skeeks\cms\oauth2;

use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use yii\base\Component;
use yii\base\InvalidConfigException;
use yii\helpers\Url;
use yii\web\ForbiddenHttpException;
use yii\web\UnauthorizedHttpException;

class Oauth2ServerComponent extends Component
{
    public $issuerPath = '/cms/oauth';
    public $tokenLifetime = 2592000;
    public $refreshTokenLifetime = 7776000;
    public $authorizationCodeLifetime = 300;
    public $resources = [];

    /**
     * @var int seconds a shown consent screen may be confirmed. The signed
     * request of the screen is rejected after it and the screen is shown again.
     */
    public $consentRequestLifetime = 900;

    /**
     * @var int seconds a given consent is remembered for the same user, client,
     * redirect URI, resource and not wider scopes; 0 asks every time.
     * Remembered only for clients on this computer (loopback redirect URI):
     * see AGENTS.md, "Consent".
     */
    public $consentLifetime = 7776000;

    /** @var int registrations allowed from one address per hour; 0 turns the limit off */
    public $registrationLimitPerIp = 30;

    /** @var int registrations allowed on the site per day; 0 turns the limit off */
    public $registrationLimitPerDay = 300;

    /** @var int seconds after which a registered client that never received a token is removed; 0 keeps them */
    public $unusedClientLifetime = 86400;

    /**
     * @var array display names of scopes for the consent screen and the profile,
     * merged over config/scope-labels.php: `'<prefix>.<area>' => ['group' => ..., 'title' => ...]`.
     * Presentation only: never used to validate or grant a scope.
     */
    public $scopeLabels = [];

    public function getIssuer(): string
    {
        return rtrim(\Yii::$app->request->hostInfo, '/').'/'.ltrim($this->issuerPath, '/');
    }

    public function getResource(string $resourceUri = null): array
    {
        $resourceUri = $this->normalizeResource($resourceUri);
        foreach ($this->resources as $id => $resource) {
            $resource = $this->normalizeResourceConfig($id, $resource);
            if ($resourceUri === '' || $resource['uri'] === $resourceUri) {
                return $resource;
            }
        }

        throw new InvalidConfigException('Unknown OAuth resource: '.$resourceUri);
    }

    public function getScopesSupported(): array
    {
        $result = [];
        foreach ($this->resources as $id => $resource) {
            $resource = $this->normalizeResourceConfig($id, $resource);
            $result = array_merge($result, $resource['scopes']);
        }
        return array_values(array_unique($result));
    }

    public function validateScopes(array $scopes, array $allowedScopes = null): bool
    {
        $allowedScopes = $allowedScopes === null ? $this->getScopesSupported() : $allowedScopes;
        return !array_diff($scopes, $allowedScopes);
    }

    public function normalizeScopes($scope): array
    {
        if (is_array($scope)) {
            return array_values(array_unique(array_filter(array_map('strval', $scope))));
        }
        $scope = trim((string)$scope);
        return $scope === '' ? [] : array_values(array_unique(preg_split('/\s+/', $scope)));
    }

    public function validateAccessToken(string $tokenValue, string $resourceUri, string $requiredScope = null): CmsOauthAccessToken
    {
        if ($tokenValue === '') {
            throw new UnauthorizedHttpException('Bearer token is required.');
        }

        $token = CmsOauthAccessToken::findActiveByToken($tokenValue);
        if (!$token || !$token->cmsUser) {
            throw new UnauthorizedHttpException('Invalid or expired bearer token.');
        }
        if (!$token->isForResource($resourceUri)) {
            throw new ForbiddenHttpException('The token was issued for another resource.');
        }
        if ($requiredScope && !$token->hasScope($requiredScope)) {
            throw new ForbiddenHttpException('Missing OAuth scope: '.$requiredScope);
        }

        return $token;
    }

    public function supportsRefreshTokens(): bool
    {
        try {
            $refresh = CmsOauthAccessToken::getDb()->getTableSchema('cms_oauth_refresh_token', true);
            $access = CmsOauthAccessToken::getDb()->getTableSchema('cms_oauth_access_token', true);
            return $refresh !== null
                && $access !== null
                && isset($access->columns['refresh_token_family'])
                && isset($access->columns['last_used_at']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * A registered resource by its id (the key in `resources`) or its URI; null when there is none.
     */
    public function findResource(string $idOrUri): ?array
    {
        if ($idOrUri === '') {
            return null;
        }
        foreach ($this->resources as $id => $resource) {
            $resource = $this->normalizeResourceConfig($id, $resource);
            if ($resource['id'] === $idOrUri || $resource['uri'] === $this->normalizeResource($idOrUri)) {
                return $resource;
            }
        }
        return null;
    }

    public function supportsConsentMemory(): bool
    {
        try {
            return (int)$this->consentLifetime > 0
                && CmsOauthAccessToken::getDb()->getTableSchema('cms_oauth_consent', true) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @var array own applications of the installation, by `client_id`:
     * `'<client_id>' => ['title' => ..., 'access' => [...], 'notes' => [...], 'revoke' => ...,
     * 'redirectUris' => [...], 'resource' => '<resource id>', 'scopes' => [...], 'allowLocalHttp' => bool]`.
     * A request inside what is declared here gets the short consent screen
     * (services\OauthOwnAppService); nothing else makes an application own.
     */
    public $ownApps = [];

    public function getScopeLabels(): array
    {
        return array_merge((array)require __DIR__.'/config/scope-labels.php', (array)$this->scopeLabels);
    }

    public function normalizeResource($resource): string
    {
        return rtrim((string)$resource, '/');
    }

    protected function normalizeResourceConfig($id, $resource): array
    {
        if (is_string($resource)) {
            $resource = ['uri' => $resource];
        }
        $resource = (array)$resource;
        $uri = $resource['uri'] ?? null;
        if (!$uri && isset($resource['route'])) {
            $uri = Url::to($resource['route'], true);
        }
        if (!$uri) {
            throw new InvalidConfigException("OAuth resource '{$id}' must define uri or route.");
        }
        return [
            'id' => is_string($id) ? $id : $this->normalizeResource($uri),
            'uri' => $this->normalizeResource($uri),
            'scopes' => $this->normalizeScopes($resource['scopes'] ?? []),
        ];
    }
}
