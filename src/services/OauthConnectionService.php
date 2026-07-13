<?php

namespace skeeks\cms\oauth2\services;

use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthAuthorizationCode;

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

        $connections = [];
        foreach ($tokens as $token) {
            if (!$token->client) {
                continue;
            }

            $clientId = (int)$token->client_id;
            if (!isset($connections[$clientId])) {
                $connections[$clientId] = [
                    'client' => $token->client,
                    'token_count' => 0,
                    'last_authorized_at' => (int)$token->created_at,
                    'expires_at' => (int)$token->expires_at,
                    'scopes' => [],
                    'resources' => [],
                ];
            }

            $connections[$clientId]['token_count']++;
            $connections[$clientId]['last_authorized_at'] = max($connections[$clientId]['last_authorized_at'], (int)$token->created_at);
            $connections[$clientId]['expires_at'] = max($connections[$clientId]['expires_at'], (int)$token->expires_at);
            $connections[$clientId]['scopes'] = array_values(array_unique(array_merge(
                $connections[$clientId]['scopes'],
                $token->getScopes()
            )));
            if ($token->resource) {
                $connections[$clientId]['resources'][] = rtrim((string)$token->resource, '/');
                $connections[$clientId]['resources'] = array_values(array_unique($connections[$clientId]['resources']));
            }
        }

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

        return CmsOauthAccessToken::getDb()->transaction(function () use ($tokenWhere, $codeWhere) {
            $revokedAt = time();
            $tokenCount = CmsOauthAccessToken::updateAll(['revoked_at' => $revokedAt], $tokenWhere);
            $codeCount = CmsOauthAuthorizationCode::updateAll(['used_at' => $revokedAt], $codeWhere);
            return $tokenCount + $codeCount;
        });
    }
}
