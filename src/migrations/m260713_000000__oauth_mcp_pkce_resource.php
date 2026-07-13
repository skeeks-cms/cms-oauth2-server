<?php

use yii\db\Migration;

// The historical name is retained because this migration may already be in migration history.
class m260713_000000__oauth_mcp_pkce_resource extends Migration
{
    public function safeUp()
    {
        $code = $this->db->getTableSchema('cms_oauth_authorization_code', true);
        if ($code && !isset($code->columns['resource'])) { $this->addColumn('cms_oauth_authorization_code', 'resource', $this->text()); }
        if ($code && !isset($code->columns['code_challenge'])) { $this->addColumn('cms_oauth_authorization_code', 'code_challenge', $this->string(128)); }
        if ($code && !isset($code->columns['code_challenge_method'])) { $this->addColumn('cms_oauth_authorization_code', 'code_challenge_method', $this->string(16)); }
        $token = $this->db->getTableSchema('cms_oauth_access_token', true);
        if ($token && !isset($token->columns['resource'])) { $this->addColumn('cms_oauth_access_token', 'resource', $this->text()); }
    }

    public function safeDown() { return true; }
}
