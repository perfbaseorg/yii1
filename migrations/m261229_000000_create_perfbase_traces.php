<?php

use Perfbase\Yii1\Buffer\DatabaseBuffer;
use Perfbase\Yii1\PerfbaseComponent;

/**
 * The table of traces that wait for `yiic perfbase sync` (sending mode
 * "database"). It takes its connection and name from the component.
 */
class m261229_000000_create_perfbase_traces extends CDbMigration
{
    public function getDbConnection()
    {
        return $this->buffer()->db();
    }

    public function safeUp()
    {
        $table = $this->buffer()->tableName();
        // MySQL's text holds only 64 kB.
        $payload = $this->getDbConnection()->getDriverName() === 'mysql' ? 'longtext' : 'text';

        $this->createTable($table, array(
            'id' => 'bigpk',
            'uuid' => 'string NOT NULL',
            'payload' => $payload . ' NOT NULL',
            'extension_version' => 'string NOT NULL',
            'wire_version' => 'integer NOT NULL',
            'created_at' => 'string NOT NULL',
            'size' => 'integer NOT NULL',
            'claim' => 'string NULL',
            'claimed_until' => 'bigint NULL',
        ));

        // Index names are one per database on PostgreSQL and SQLite.
        $name = preg_replace('/\W/', '_', $table);
        $this->createIndex('idx_' . $name . '_claim', $table, 'claim');
        // The order of sending.
        $this->createIndex('idx_' . $name . '_order', $table, 'created_at, id');

        return true;
    }

    public function safeDown()
    {
        $this->dropTable($this->buffer()->tableName());

        return true;
    }

    private function buffer(): DatabaseBuffer
    {
        $component = PerfbaseComponent::current();
        $config = $component === null ? array() : $component->getConfig();

        return new DatabaseBuffer($config['sending'] ?? array());
    }
}
