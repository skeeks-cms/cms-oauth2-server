<?php

namespace skeeks\cms\oauth2\services;

use skeeks\cms\oauth2\models\CmsOauthAccessToken;
use skeeks\cms\oauth2\models\CmsOauthAuthorizationCode;
use skeeks\cms\oauth2\models\CmsOauthClient;
use skeeks\cms\oauth2\models\CmsOauthRefreshToken;
use skeeks\cms\oauth2\Oauth2ServerComponent;
use Yii;
use yii\base\BaseObject;
use yii\helpers\Json;
use yii\web\BadRequestHttpException;

class OauthTokenService extends BaseObject
{
    /** @var Oauth2ServerComponent */
    public $server;

    public function exchangeAuthorizationCode(CmsOauthClient $client, CmsOauthAuthorizationCode $authCode, string $resource): array
    {
        $supportsRefresh = $this->server->supportsRefreshTokens();
        $familyId = $supportsRefresh ? hash('sha256', Yii::$app->security->generateRandomString(64)) : null;
        $plainAccessToken = Yii::$app->security->generateRandomString(64);
        $plainRefreshToken = $supportsRefresh ? Yii::$app->security->generateRandomString(64) : null;
        $accessToken = $this->createAccessToken(
            $client,
            (int)$authCode->cms_user_id,
            (string)$authCode->scopes,
            $resource,
            $familyId,
            $plainAccessToken
        );
        $refreshToken = $supportsRefresh
            ? $this->createRefreshToken(
                $client,
                (int)$authCode->cms_user_id,
                (string)$authCode->scopes,
                $resource,
                $familyId,
                $plainRefreshToken
            )
            : null;

        $transaction = CmsOauthAuthorizationCode::getDb()->beginTransaction();
        try {
            $consumed = CmsOauthAuthorizationCode::updateAll(
                ['used_at' => time()],
                ['id' => $authCode->id, 'used_at' => null]
            );
            if ($consumed !== 1) {
                throw new BadRequestHttpException('Authorization code has already been used.');
            }
            $this->saveToken($accessToken, 'access');
            if ($refreshToken) { $this->saveToken($refreshToken, 'refresh'); }
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->getIsActive()) { $transaction->rollBack(); }
            throw $e;
        }

        return $this->tokenResponse($plainAccessToken, $plainRefreshToken, $accessToken, $refreshToken);
    }

    public function refresh(CmsOauthClient $client, string $plainRefreshToken): array
    {
        if (!$this->server->supportsRefreshTokens()) {
            throw new BadRequestHttpException('Refresh tokens are not available until the OAuth migration is applied.');
        }
        $current = CmsOauthRefreshToken::findByToken($plainRefreshToken);
        if (!$current || (int)$current->client_id !== (int)$client->id) {
            throw new BadRequestHttpException('Invalid refresh token.');
        }
        if ($current->used_at) {
            $this->revokeFamily($current);
            throw new BadRequestHttpException('Refresh token reuse detected. The OAuth session has been revoked.');
        }
        if ($current->revoked_at || (int)$current->expires_at <= time()) {
            throw new BadRequestHttpException('Refresh token is expired or revoked.');
        }

        $newPlainAccessToken = Yii::$app->security->generateRandomString(64);
        $newPlainRefreshToken = Yii::$app->security->generateRandomString(64);
        $accessToken = $this->createAccessToken(
            $client,
            (int)$current->cms_user_id,
            (string)$current->scopes,
            (string)$current->resource,
            (string)$current->family_id,
            $newPlainAccessToken
        );
        $refreshToken = $this->createRefreshToken(
            $client,
            (int)$current->cms_user_id,
            (string)$current->scopes,
            (string)$current->resource,
            (string)$current->family_id,
            $newPlainRefreshToken
        );

        $transaction = CmsOauthRefreshToken::getDb()->beginTransaction();
        try {
            $consumed = CmsOauthRefreshToken::updateAll(
                ['used_at' => time()],
                ['id' => $current->id, 'used_at' => null, 'revoked_at' => null]
            );
            if ($consumed !== 1) {
                $this->revokeFamilyRows($current);
                $transaction->commit();
                throw new BadRequestHttpException('Refresh token reuse detected. The OAuth session has been revoked.');
            }
            $this->saveToken($accessToken, 'access');
            $this->saveToken($refreshToken, 'refresh');
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->getIsActive()) { $transaction->rollBack(); }
            throw $e;
        }

        return $this->tokenResponse($newPlainAccessToken, $newPlainRefreshToken, $accessToken, $refreshToken);
    }

    protected function createAccessToken(CmsOauthClient $client, int $cmsUserId, string $scopes, string $resource, ?string $familyId, string $plainToken): CmsOauthAccessToken
    {
        $token = new CmsOauthAccessToken([
            'created_at' => time(),
            'client_id' => $client->id,
            'cms_user_id' => $cmsUserId,
            'token_hash' => CmsOauthAccessToken::hashToken($plainToken),
            'scopes' => $scopes,
            'resource' => $resource,
            'expires_at' => time() + (int)$this->server->tokenLifetime,
        ]);
        if ($familyId !== null && $token->hasAttribute('refresh_token_family')) {
            $token->refresh_token_family = $familyId;
        }
        return $token;
    }

    protected function createRefreshToken(CmsOauthClient $client, int $cmsUserId, string $scopes, string $resource, string $familyId, string $plainToken): CmsOauthRefreshToken
    {
        return new CmsOauthRefreshToken([
            'created_at' => time(),
            'client_id' => $client->id,
            'cms_user_id' => $cmsUserId,
            'token_hash' => CmsOauthRefreshToken::hashToken($plainToken),
            'family_id' => $familyId,
            'scopes' => $scopes,
            'resource' => $resource,
            'expires_at' => time() + (int)$this->server->refreshTokenLifetime,
        ]);
    }

    protected function tokenResponse(string $plainAccessToken, ?string $plainRefreshToken, CmsOauthAccessToken $accessToken, ?CmsOauthRefreshToken $refreshToken): array
    {
        $result = [
            'access_token' => $plainAccessToken,
            'token_type' => 'Bearer',
            'expires_in' => max(0, (int)$accessToken->expires_at - time()),
            'scope' => implode(' ', (array)Json::decode((string)$accessToken->scopes)),
        ];
        if ($plainRefreshToken !== null && $refreshToken !== null) {
            $result['refresh_token'] = $plainRefreshToken;
            $result['refresh_token_expires_in'] = max(0, (int)$refreshToken->expires_at - time());
        }
        return $result;
    }

    protected function saveToken($token, string $type): void
    {
        if (!$token->save()) {
            throw new BadRequestHttpException('Failed to create '.$type.' token: '.$this->errors($token));
        }
    }

    protected function revokeFamily(CmsOauthRefreshToken $token): void
    {
        CmsOauthRefreshToken::getDb()->transaction(function () use ($token) {
            $this->revokeFamilyRows($token);
        });
    }

    protected function revokeFamilyRows(CmsOauthRefreshToken $token): void
    {
        $where = [
            'client_id' => (int)$token->client_id,
            'cms_user_id' => (int)$token->cms_user_id,
            'family_id' => (string)$token->family_id,
            'revoked_at' => null,
        ];
        $revokedAt = time();
        CmsOauthRefreshToken::updateAll(['revoked_at' => $revokedAt], $where);
        CmsOauthAccessToken::updateAll(['revoked_at' => $revokedAt], [
            'client_id' => (int)$token->client_id,
            'cms_user_id' => (int)$token->cms_user_id,
            'refresh_token_family' => (string)$token->family_id,
            'revoked_at' => null,
        ]);
    }

    protected function errors($model): string
    {
        return implode('; ', array_map(function ($errors) { return implode(', ', $errors); }, $model->getErrors()));
    }
}
