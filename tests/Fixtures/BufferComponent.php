<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Fixtures;

use Perfbase\Yii1\Buffer\Sender;
use Perfbase\Yii1\Buffer\TraceBuffer;

/**
 * Sends to the test ingest: the SDK's Config only takes https.
 */
class BufferComponent extends TestPerfbaseComponent
{
    /** @var string */
    public $testUrl = 'http://127.0.0.1:1';

    public function createSender(TraceBuffer $buffer): Sender
    {
        return new Sender($buffer, (string) $this->testUrl, (string) $this->api_key, (int) $this->timeout);
    }
}
