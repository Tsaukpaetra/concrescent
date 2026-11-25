<?php

namespace CM3_Lib\models\webhook;

use CM3_Lib\database\Column as cm_Column;

class template extends \CM3_Lib\database\Table
{
    protected function setupTableDefinitions(): void
    {
        $this->TableName = 'Webhook_Templates';
        $this->ColumnDefs = array(
            'instance_id'      => new cm_Column('INT', null, false, false, false, true),
            'context_code'     => new cm_Column('VARCHAR', '3', false),
            'name'             => new cm_Column('VARCHAR', 255, false),
            'active'            => new cm_Column('BOOLEAN', null, false, defaultValue: 'false'),
            'payload_template'  => new cm_Column('TEXT', null, true),
            'description'       => new cm_Column('VARCHAR', 500, true),
        );
        $this->IndexDefs = array(
            new \CM3_Lib\database\ColumnIndex(['instance_id']),
        );
        $this->PrimaryKeys = array('instance_id' => false, 'context_code' => false, 'name' => false);
        $this->DefaultSearchColumns = array('name', 'payload_template');
    }
}
