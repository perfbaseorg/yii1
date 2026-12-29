<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Fixtures;

use Perfbase\Yii1\Buffer\FileBuffer;

/**
 * A disk that fills up in the middle of the payload.
 */
class ShortWriteBuffer extends FileBuffer
{
    private int $writes = 0;

    protected function put($handle, string $bytes): bool
    {
        if (++$this->writes < 2) {
            return parent::put($handle, $bytes);
        }

        fwrite($handle, substr($bytes, 0, 2));

        return false;
    }
}
