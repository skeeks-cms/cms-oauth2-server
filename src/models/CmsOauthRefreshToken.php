<?php

namespace skeeks\cms\oauth2\models;

use skeeks\cms\base\ActiveRecord;
use skeeks\cms\models\CmsUser;
use yii\helpers\Json;

class CmsOauthRefreshToken extends ActiveRecord
{
    public static function tableName() { return 'cms_oauth_refresh_token'; }

    public function rules()
    {
        return [
            [['client_id', 'cms_user_id', 'token_hash', 'family_id', 'expires_at'], 'required'],
            [['client_id', 'cms_user_id', 'created_at', 'expires_at', 'used_at', 'revoked_at'], 'integer'],
            [['scopes', 'resource'], 'string'],
            [['token_hash', 'family_id'], 'string', 'max' => 64],
        ];
    }

    public static function hashToken($token) { return hash('sha256', (string)$token); }

    public static function findByToken($token)
    {
        return static::find()->andWhere(['token_hash' => static::hashToken($token)])->one();
    }

    public function isActive(): bool
    {
        return !$this->used_at && !$this->revoked_at && (int)$this->expires_at > time();
    }

    public function getScopes(): array { return (array)Json::decode((string)$this->scopes); }
    public function getClient() { return $this->hasOne(CmsOauthClient::class, ['id' => 'client_id']); }
    public function getCmsUser() { return $this->hasOne(CmsUser::class, ['id' => 'cms_user_id']); }
}
