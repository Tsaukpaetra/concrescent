<?php

namespace CM3_Lib\models\webhook;

use CM3_Lib\database\Column as cm_Column;
use CM3_Lib\database\ColumnIndex;

class log extends \CM3_Lib\database\Table
{
    protected function setupTableDefinitions(): void
    {
        $this->TableName = 'Webhook_Log';
        $this->ColumnDefs = array(
            'id'              => new cm_Column('BIGINT', null, false, true, false, true, null, true),
            'event_id'        => new cm_Column('INT', null, false),
            'instance_id'     => new cm_Column('INT', null, false),
            'context_code'    => new cm_Column('VARCHAR', '3', false),
            'template_name'   => new cm_Column('VARCHAR', 255, false),
            'event_type'      => new cm_Column('VARCHAR', 100, false),
            'request_url'     => new cm_Column('VARCHAR', 1024, false),
            'request_method'  => new cm_Column('VARCHAR', 10, false),
            'request_headers' => new cm_Column('JSON', null, true),
            'request_body'    => new cm_Column('TEXT', null, true),
            'request_body_md5'=> new cm_Column('CHAR', 32, true),
            'request_data'    => new cm_Column('TEXT', null, true),
            'request_data_md5'=> new cm_Column('CHAR', 32, true),
            'meta'            => new cm_Column('JSON', null, true),
            'response_status' => new cm_Column('INT', null, true),
            'response_body'   => new cm_Column('TEXT', null, true),
            'attempt'         => new cm_Column('INT', null, false, defaultValue: '0'),
            'max_attempts'    => new cm_Column('INT', null, false),
            'pending'         => new cm_Column('BOOLEAN', null, false, defaultValue: 'true'),
            'success'         => new cm_Column('BOOLEAN', null, true),
            'error'           => new cm_Column('VARCHAR', 1024, true),
            'queued_time'     => new cm_Column('TIMESTAMP', null, true),
            'retry_after'     => new cm_Column('TIMESTAMP', null, true),
            'date_created'    => new cm_Column('TIMESTAMP', null, false, false, false, false, 'CURRENT_TIMESTAMP'),
            'date_modified'   => new cm_Column('TIMESTAMP', null, false, false, false, false, 'CURRENT_TIMESTAMP', false, 'ON UPDATE CURRENT_TIMESTAMP'),
        );
        $this->IndexDefs = array(
            new ColumnIndex(['instance_id']),
            new ColumnIndex(['event_id']),
            new ColumnIndex(['success']),
            new ColumnIndex(['pending', 'queued_time']),
            new ColumnIndex(['retry_after']),
        );
        $this->PrimaryKeys = array('id' => false);
        $this->DefaultSearchColumns = array('id', 'instance_id', 'event_id');
    }
}
