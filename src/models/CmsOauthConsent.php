<?php

namespace skeeks\cms\oauth2\models;

use skeeks\cms\base\ActiveRecord;
use skeeks\cms\models\CmsUser;
use yii\helpers\Json;

/**
 * A consent a user gave on the consent screen and that is remembered:
 * one row per user, client and resource (services\OauthConsentService).
 */
class CmsOauthConsent extends ActiveRecord
{
    public static function tableName() { return 'cms_oauth_consent'; }

    public function rules()
    {
        return [
            [['client_id', 'cms_user_id', 'resource_hash', 'expires_at'], 'required'],
            [['client_id', 'cms_user_id', 'created_at', 'updated_at', 'expires_at'], 'integer'],
            [['redirect_uri', 'resource', 'scopes'], 'string'],
            [['resource_hash'], 'string', 'max' => 64],
        ];
    }

    public static function hashResource($resource) { return hash('sha256', rtrim((string)$resource, '/')); }
    public function getScopes(): array { return (array)Json::decode((string)$this->scopes); }
    public function getClient() { return $this->hasOne(CmsOauthClient::class, ['id' => 'client_id']); }
    public function getCmsUser() { return $this->hasOne(CmsUser::class, ['id' => 'cms_user_id']); }
}
