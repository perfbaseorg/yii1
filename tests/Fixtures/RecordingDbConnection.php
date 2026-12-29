<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Fixtures;

class RecordingDbConnection extends \CDbConnection
{
    /** @var array<int, string> */
    public array $statements = [];

    /**
     * @param mixed $query
     * @return \CDbCommand
     */
    public function createCommand($query = null)
    {
        $this->statements[] = is_string($query) ? $query : '';

        return parent::createCommand($query);
    }
}
