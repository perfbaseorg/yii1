<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Fixtures;

use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Perfbase;
use Perfbase\Yii1\Support\PerfbaseClientProvider;

class TestPerfbaseClientProvider extends PerfbaseClientProvider
{
    public static ?Perfbase $client = null;
    public static ?ExtensionInterface $sharedExtension = null;

    public function __construct()
    {
    }

    public function getClient(): ?Perfbase
    {
        return self::$client;
    }

    public function getExtension(): ExtensionInterface
    {
        return self::$sharedExtension ?? new CollectingExtension();
    }
}
