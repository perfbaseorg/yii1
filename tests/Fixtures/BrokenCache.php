<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Fixtures;

class BrokenCache extends \CDummyCache
{
    public function get($id)
    {
        throw new \RuntimeException('cache down');
    }

    public function set($id, $value, $expire = 0, $dependency = null)
    {
        throw new \RuntimeException('cache down');
    }

    public function add($id, $value, $expire = 0, $dependency = null)
    {
        throw new \RuntimeException('cache down');
    }
}
