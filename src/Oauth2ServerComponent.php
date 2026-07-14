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
