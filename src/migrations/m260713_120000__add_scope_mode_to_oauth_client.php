<?php

use yii\db\Migration;

class m260713_120000__add_scope_mode_to_oauth_client extends Migration
{
    public function safeUp()
    {
        $table = $this->db->getTableSchema('cms_oauth_client', true);
        if ($table && !isset($table->columns['scope_mode'])) {
            $this->addColumn(
                'cms_oauth_client',
                'scope_mode',
                $this->string(16)->notNull()->defaultValue('dynamic')
            );
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('cms_oauth_client', true);
        if ($table && isset($table->columns['scope_mode'])) {
            $this->dropColumn('cms_oauth_client', 'scope_mode');
        }
    }
}
