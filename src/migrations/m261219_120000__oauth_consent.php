<?php

use yii\db\Migration;

/**
 * Consent screen: remembered consents and the address a client was registered from.
 *
 * Every step adds only what is missing, so a run stopped between statements can
 * be repeated. Rolling back drops remembered consents and registration
 * addresses: both are derived state, their loss means only that the consent
 * screen is shown again and the hourly registration limit starts from zero.
 * Issued tokens are not touched.
 */
class m261219_120000__oauth_consent extends Migration
{
    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql'
            ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB'
            : null;

        if (!$this->db->getTableSchema('cms_oauth_consent', true)) {
            $this->createTable('cms_oauth_consent', [
                'id' => $this->primaryKey(),
                'created_at' => $this->integer(),
                'updated_at' => $this->integer(),
                'client_id' => $this->integer()->notNull(),
                'cms_user_id' => $this->integer()->notNull(),
                'resource_hash' => $this->string(64)->notNull(),
                'resource' => $this->text(),
                'redirect_uri' => $this->text(),
                'scopes' => $this->text(),
                'expires_at' => $this->integer()->notNull(),
            ], $options);
        }
        if (!$this->hasIndex('cms_oauth_consent', 'cms_oauth_consent__grant')) {
            $this->createIndex('cms_oauth_consent__grant', 'cms_oauth_consent', ['client_id', 'cms_user_id', 'resource_hash'], true);
        }
        if (!$this->hasIndex('cms_oauth_consent', 'cms_oauth_consent__user')) {
            $this->createIndex('cms_oauth_consent__user', 'cms_oauth_consent', 'cms_user_id');
        }
        if ($this->db->driverName === 'mysql') {
            if (!$this->hasForeignKey('cms_oauth_consent', 'cms_oauth_consent__fk_client')) {
                $this->addForeignKey('cms_oauth_consent__fk_client', 'cms_oauth_consent', 'client_id', 'cms_oauth_client', 'id', 'CASCADE', 'CASCADE');
            }
            if (!$this->hasForeignKey('cms_oauth_consent', 'cms_oauth_consent__fk_user')) {
                $this->addForeignKey('cms_oauth_consent__fk_user', 'cms_oauth_consent', 'cms_user_id', '{{%cms_user}}', 'id', 'CASCADE', 'CASCADE');
            }
        }

        $client = $this->db->getTableSchema('cms_oauth_client', true);
        if ($client && !isset($client->columns['registered_ip'])) {
            $this->addColumn('cms_oauth_client', 'registered_ip', $this->string(45));
        }
        if ($client && !$this->hasIndex('cms_oauth_client', 'cms_oauth_client__created_at')) {
            $this->createIndex('cms_oauth_client__created_at', 'cms_oauth_client', 'created_at');
        }
    }

    public function safeDown()
    {
        $client = $this->db->getTableSchema('cms_oauth_client', true);
        if ($client && $this->hasIndex('cms_oauth_client', 'cms_oauth_client__created_at')) {
            $this->dropIndex('cms_oauth_client__created_at', 'cms_oauth_client');
        }
        if ($client && isset($client->columns['registered_ip'])) {
            $this->dropColumn('cms_oauth_client', 'registered_ip');
        }
        if ($this->db->getTableSchema('cms_oauth_consent', true)) {
            $this->dropTable('cms_oauth_consent');
        }
    }

    protected function hasIndex(string $table, string $name): bool
    {
        if (!$this->db->getTableSchema($table, true)) {
            return false;
        }
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $index) {
            if ($index->name === $name) {
                return true;
            }
        }
        return false;
    }

    protected function hasForeignKey(string $table, string $name): bool
    {
        $schema = $this->db->getTableSchema($table, true);
        return $schema !== null && isset($schema->foreignKeys[$name]);
    }
}
