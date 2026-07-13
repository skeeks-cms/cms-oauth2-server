<?php

namespace skeeks\cms\oauth2\models;

use skeeks\cms\base\ActiveRecord;
use yii\helpers\Json;

class CmsOauthClient extends ActiveRecord
{
    const SCOPE_MODE_DYNAMIC = 'dynamic';
    const SCOPE_MODE_FIXED = 'fixed';

    public static function tableName() { return 'cms_oauth_client'; }

    public function rules()
    {
        return [
            [['client_id', 'secret_hash', 'name'], 'required'],
            [['created_at', 'updated_at'], 'integer'],
            [['redirect_uris', 'scopes'], 'string'],
            [['is_active'], 'boolean'],
            [['client_id'], 'string', 'max' => 128],
            [['secret_hash', 'name'], 'string', 'max' => 255],
            [['scope_mode'], 'in', 'range' => [self::SCOPE_MODE_DYNAMIC, self::SCOPE_MODE_FIXED]],
        ];
    }

    public static function findActiveByClientId($clientId)
    {
        return static::find()->andWhere(['client_id' => (string)$clientId, 'is_active' => 1])->one();
    }

    public function validateSecret($secret) { return password_verify((string)$secret, (string)$this->secret_hash); }
    public function allowsRedirectUri($uri) { return in_array((string)$uri, $this->getRedirectUris(), true); }
    public function allowsScopes(array $scopes, ?array $supportedScopes = null)
    {
        $allowedScopes = $this->usesDynamicScopes() && $supportedScopes !== null ? $supportedScopes : $this->getScopes();
        return !array_diff($scopes, $allowedScopes);
    }
    public function usesDynamicScopes() { return $this->scope_mode !== self::SCOPE_MODE_FIXED; }
    public function getRedirectUris() { return (array)Json::decode((string)$this->redirect_uris); }
    public function getScopes() { return (array)Json::decode((string)$this->scopes); }
}
