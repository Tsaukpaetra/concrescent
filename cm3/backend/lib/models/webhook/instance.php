<?php

namespace CM3_Lib\models\webhook;

use CM3_Lib\database\Column as cm_Column;
use CM3_Lib\database\ColumnIndex;

class instance extends \CM3_Lib\database\Table
{
    protected function setupTableDefinitions(): void
    {
        $this->TableName = 'Webhook_Instance';
        $this->ColumnDefs = array(
            'id'               => new cm_Column('INT', null, false, true, false, true, null, true),
            'event_id'         => new cm_Column('INT', null, false),
            'name'             => new cm_Column('VARCHAR', 255, false),
            'provider_key'     => new cm_Column('VARCHAR', 50, false),
            'endpoint'         => new cm_Column('VARCHAR', 512, false),
            'method'           => new cm_Column('VARCHAR', 10, false, defaultValue: '"POST"'),
            'headers'          => new cm_Column('JSON', null, true),
            'event_filter'     => new cm_Column('JSON', null, true),
            'max_retries'      => new cm_Column('INT', null, false, defaultValue: '3'),
            'retry_backoff_ms' => new cm_Column('INT', null, false, defaultValue: '1000'),
            'active'           => new cm_Column('BOOLEAN', null, false, defaultValue: 'true'),
            'queue'            => new cm_Column('BOOLEAN', null, false, defaultValue: 'false'),
            'date_created'     => new cm_Column('TIMESTAMP', null, false, false, false, false, 'CURRENT_TIMESTAMP'),
            'date_modified'    => new cm_Column('TIMESTAMP', null, false, false, false, false, 'CURRENT_TIMESTAMP', false, 'ON UPDATE CURRENT_TIMESTAMP'),
        );
        $this->IndexDefs = array(
            new ColumnIndex(['event_id']),
            new ColumnIndex(['active']),
        );
        $this->PrimaryKeys = array('id' => false);
        $this->DefaultSearchColumns = array('id','name', 'provider_key', 'active');
    }
}
