<?php

namespace skeeks\cms\oauth2\services;

use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthAuthorizationCode;
use skeeks\cms\oauth2\models\CmsOauthConsent;
use skeeks\cms\oauth2\models\CmsOauthRefreshToken;
use Yii;

class OauthConnectionService
{
    public function getActiveConnections($cmsUserId): array
    {
        $tokens = CmsOauthAccessToken::find()
            ->with('client')
            ->andWhere(['cms_user_id' => (int)$cmsUserId, 'revoked_at' => null])
            ->andWhere(['>', 'expires_at', time()])
            ->orderBy(['created_at' => SORT_DESC])
            ->all();

        $supportsRefresh = Yii::$app->get('oauth2Server')->supportsRefreshTokens();
        $refreshTokens = $supportsRefresh
            ? CmsOauthRefreshToken::find()
                ->with('client')
                ->andWhere(['cms_user_id' => (int)$cmsUserId, 'used_at' => null, 'revoked_at' => null])
                ->andWhere(['>', 'expires_at', time()])
                ->orderBy(['created_at' => SORT_DESC])
                ->all()
            : [];

        $connections = [];
        foreach ($tokens as $token) {
            if (!$token->client) {
                continue;
            }

            $clientId = (int)$token->client_id;
            $this->ensureConnection($connections, $clientId, $token->client);

            $connections[$clientId]['access_token_count']++;
            $connections[$clientId]['last_issued_at'] = max($connections[$clientId]['last_issued_at'], (int)$token->created_at);
            $lastUsedAt = $token->hasAttribute('last_used_at') ? (int)$token->last_used_at : 0;
            $connections[$clientId]['last_used_at'] = max($connections[$clientId]['last_used_at'], $lastUsedAt);
            $connections[$clientId]['access_expires_at'] = max($connections[$clientId]['access_expires_at'], (int)$token->expires_at);
            $familyId = $token->hasAttribute('refresh_token_family') ? $token->refresh_token_family : null;
            $sessionKey = $familyId
                ? 'refresh:'.$familyId
                : 'access:'.$token->id;
            $connections[$clientId]['session_keys'][$sessionKey] = true;
            $connections[$clientId]['scopes'] = array_values(array_unique(array_merge(
                $connections[$clientId]['scopes'],
                $token->getScopes()
            )));
            if ($token->resource) {
                $connections[$clientId]['resources'][] = rtrim((string)$token->resource, '/');
                $connections[$clientId]['resources'] = array_values(array_unique($connections[$clientId]['resources']));
            }
        }

        foreach ($refreshTokens as $refreshToken) {
            if (!$refreshToken->client) {
                continue;
            }

            $clientId = (int)$refreshToken->client_id;
            $this->ensureConnection($connections, $clientId, $refreshToken->client);
            $connections[$clientId]['refresh_token_count']++;
            $connections[$clientId]['last_issued_at'] = max($connections[$clientId]['last_issued_at'], (int)$refreshToken->created_at);
            $connections[$clientId]['refresh_expires_at'] = max($connections[$clientId]['refresh_expires_at'], (int)$refreshToken->expires_at);
            $connections[$clientId]['session_keys']['refresh:'.$refreshToken->family_id] = true;
            $connections[$clientId]['scopes'] = array_values(array_unique(array_merge(
                $connections[$clientId]['scopes'],
                $refreshToken->getScopes()
            )));
            if ($refreshToken->resource) {
                $connections[$clientId]['resources'][] = rtrim((string)$refreshToken->resource, '/');
                $connections[$clientId]['resources'] = array_values(array_unique($connections[$clientId]['resources']));
            }
        }

        // A remembered consent lets the client connect again without the screen:
        // it is a connection the user must be able to see and revoke even with no live token.
        if (Yii::$app->get('oauth2Server')->supportsConsentMemory()) {
            $consents = CmsOauthConsent::find()
                ->with('client')
                ->andWhere(['cms_user_id' => (int)$cmsUserId])
                ->andWhere(['>', 'expires_at', time()])
                ->all();
            foreach ($consents as $consent) {
                if (!$consent->client) {
                    continue;
                }
                $clientId = (int)$consent->client_id;
                $this->ensureConnection($connections, $clientId, $consent->client);
                $connections[$clientId]['consent_expires_at'] = max($connections[$clientId]['consent_expires_at'], (int)$consent->expires_at);
                $connections[$clientId]['last_issued_at'] = max($connections[$clientId]['last_issued_at'], (int)$consent->updated_at);
                if (!$connections[$clientId]['scopes']) {
                    $connections[$clientId]['scopes'] = $consent->getScopes();
                }
            }
        }

        $clients = new OauthClientService(['server' => Yii::$app->get('oauth2Server')]);
        foreach ($connections as &$connection) {
            $hosts = [];
            foreach ($connection['client']->getRedirectUris() as $uri) {
                $target = $clients->describeRedirectUri($uri);
                $hosts[$target['loopback'] ? 'приложение на компьютере' : $target['host']] = true;
            }
            $connection['targets'] = array_keys($hosts);
            $connection['session_count'] = count($connection['session_keys']);
            unset($connection['session_keys']);
        }
        unset($connection);

        return array_values($connections);
    }

    public function revokeConnection($cmsUserId, $clientId): int
    {
        return $this->revoke($cmsUserId, $clientId);
    }

    public function revokeAll($cmsUserId): int
    {
        return $this->revoke($cmsUserId);
    }

    protected function revoke($cmsUserId, $clientId = null): int
    {
        $tokenWhere = ['cms_user_id' => (int)$cmsUserId, 'revoked_at' => null];
        $codeWhere = ['cms_user_id' => (int)$cmsUserId, 'used_at' => null];
        if ($clientId !== null) {
            $tokenWhere['client_id'] = (int)$clientId;
            $codeWhere['client_id'] = (int)$clientId;
        }

        $supportsRefresh = Yii::$app->get('oauth2Server')->supportsRefreshTokens();
        $refreshWhere = $supportsRefresh ? ['cms_user_id' => (int)$cmsUserId, 'revoked_at' => null] : null;
        if ($refreshWhere !== null && $clientId !== null) { $refreshWhere['client_id'] = (int)$clientId; }

        $consentWhere = Yii::$app->get('oauth2Server')->supportsConsentMemory() ? ['cms_user_id' => (int)$cmsUserId] : null;
        if ($consentWhere !== null && $clientId !== null) { $consentWhere['client_id'] = (int)$clientId; }

        return CmsOauthAccessToken::getDb()->transaction(function () use ($tokenWhere, $codeWhere, $refreshWhere, $consentWhere) {
            $revokedAt = time();
            // The remembered consent goes first: a revoked client must ask the user again.
            $consentCount = $consentWhere === null ? 0 : CmsOauthConsent::deleteAll($consentWhere);
            $tokenCount = CmsOauthAccessToken::updateAll(['revoked_at' => $revokedAt], $tokenWhere);
            $refreshCount = $refreshWhere === null
                ? 0
                : CmsOauthRefreshToken::updateAll(['revoked_at' => $revokedAt], $refreshWhere);
            $codeCount = CmsOauthAuthorizationCode::updateAll(['used_at' => $revokedAt], $codeWhere);
            return $tokenCount + $refreshCount + $codeCount + $consentCount;
        });
    }

    protected function ensureConnection(array &$connections, int $clientId, $client): void
    {
        if (isset($connections[$clientId])) {
            return;
        }
        $connections[$clientId] = [
            'client' => $client,
            'session_keys' => [],
            'session_count' => 0,
            'access_token_count' => 0,
            'refresh_token_count' => 0,
            'last_issued_at' => 0,
            'last_used_at' => 0,
            'access_expires_at' => 0,
            'refresh_expires_at' => 0,
            'consent_expires_at' => 0,
            'targets' => [],
            'scopes' => [],
            'resources' => [],
        ];
    }
}
