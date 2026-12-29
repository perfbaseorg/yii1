<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Fixtures;

/**
 * Commands of an application, for `perfbase show --run`.
 */
class OrdersCommand extends \CConsoleCommand
{
    public static ?CollectingExtension $extension = null;

    /**
     * @param mixed $limit
     */
    public function actionImport($limit = ''): int
    {
        $this->record('import of ' . $limit);
        echo "imported\n";

        return 3;
    }

    public function actionFail(): int
    {
        $this->record('failing');
        throw new \RuntimeException('made-up failure');
    }

    private function record(string $call): void
    {
        if (self::$extension !== null) {
            self::$extension->call($call);
        }
    }
}
