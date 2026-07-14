<?php

use yii\db\Migration;

class m260714_130000__oauth_refresh_tokens extends Migration
{
    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql'
            ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB'
            : null;

        if (!$this->db->getTableSchema('cms_oauth_refresh_token', true)) {
            $this->createTable('cms_oauth_refresh_token', [
                'id' => $this->primaryKey(),
                'created_at' => $this->integer(),
                'client_id' => $this->integer()->notNull(),
                'cms_user_id' => $this->integer()->notNull(),
                'token_hash' => $this->string(64)->notNull(),
                'family_id' => $this->string(64)->notNull(),
                'scopes' => $this->text(),
                'resource' => $this->text(),
                'expires_at' => $this->integer()->notNull(),
                'used_at' => $this->integer(),
                'revoked_at' => $this->integer(),
            ], $options);
            $this->createIndex('cms_oauth_refresh_token__token_hash', 'cms_oauth_refresh_token', 'token_hash', true);
            $this->createIndex('cms_oauth_refresh_token__family', 'cms_oauth_refresh_token', 'family_id');
            $this->createIndex('cms_oauth_refresh_token__client', 'cms_oauth_refresh_token', 'client_id');
            $this->createIndex('cms_oauth_refresh_token__user', 'cms_oauth_refresh_token', 'cms_user_id');
            $this->addForeignKey('cms_oauth_refresh_token__fk_client', 'cms_oauth_refresh_token', 'client_id', 'cms_oauth_client', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey('cms_oauth_refresh_token__fk_user', 'cms_oauth_refresh_token', 'cms_user_id', '{{%cms_user}}', 'id', 'CASCADE', 'CASCADE');
        }

        $accessToken = $this->db->getTableSchema('cms_oauth_access_token', true);
        if ($accessToken && !isset($accessToken->columns['refresh_token_family'])) {
            $this->addColumn('cms_oauth_access_token', 'refresh_token_family', $this->string(64));
            $this->createIndex('cms_oauth_access_token__refresh_family', 'cms_oauth_access_token', 'refresh_token_family');
        }
        if ($accessToken && !isset($accessToken->columns['last_used_at'])) {
            $this->addColumn('cms_oauth_access_token', 'last_used_at', $this->integer());
        }
    }

    public function safeDown()
    {
        $accessToken = $this->db->getTableSchema('cms_oauth_access_token', true);
        if ($accessToken && isset($accessToken->columns['last_used_at'])) {
            $this->dropColumn('cms_oauth_access_token', 'last_used_at');
        }
        if ($accessToken && isset($accessToken->columns['refresh_token_family'])) {
            $this->dropIndex('cms_oauth_access_token__refresh_family', 'cms_oauth_access_token');
            $this->dropColumn('cms_oauth_access_token', 'refresh_token_family');
        }
        if ($this->db->getTableSchema('cms_oauth_refresh_token', true)) {
            $this->dropTable('cms_oauth_refresh_token');
        }
    }
}
