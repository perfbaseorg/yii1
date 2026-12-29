<?php

/*
 * A second process for the tests: the console application of PERFBASE_WORKER
 * (JSON) running the command given as arguments, as `./yiic` would.
 */

declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';

// As the README asks of Yii 1.1 applications on PHP 8.5 and newer.
if (PHP_VERSION_ID >= 80500) {
    error_reporting(E_ALL & ~E_DEPRECATED);
}

$settings = json_decode((string) getenv('PERFBASE_WORKER'), true);

$app = new CConsoleApplication([
    'basePath' => $settings['directory'],
    'preload' => ['log', 'perfbase'],
    'components' => [
        'log' => [
            'class' => 'CLogRouter',
            'routes' => [['class' => 'CFileLogRoute', 'categories' => 'perfbase', 'logFile' => $settings['name'] . '.messages']],
        ],
        'db' => $settings['db'],
        'perfbase' => [
            'class' => Perfbase\Yii1\Tests\Fixtures\BufferComponent::class,
            'enabled' => true,
            'sample_rate' => 1.0,
            'api_key' => $settings['api_key'],
            'testUrl' => $settings['url'],
            'sending' => $settings['sending'],
        ],
    ],
]);
// Yii's own commands, as yiic adds them.
$app->getCommandRunner()->addCommands(Yii::getPathOfAlias('system.cli.commands'));

// Booting takes long enough for one run to finish before the next has begun.
$gate = getenv('PERFBASE_WORKER_GATE');
if ($gate) {
    touch($gate . '-' . getmypid());
    for ($i = 0; $i < 6000 && !file_exists($gate); $i++) {
        usleep(10000);
        clearstatcache();
    }
}

$before = memory_get_usage();
// run() ends the process itself.
register_shutdown_function(static function () use ($before, $settings): void {
    // What the command needed on top of the booted app.
    echo 'peak=' . (memory_get_peak_usage() - $before) . "\n";
    Yii::getLogger()->flush(true);
    foreach (@file($settings['directory'] . '/runtime/' . $settings['name'] . '.messages') ?: [] as $line) {
        // Without the time and level in front.
        echo 'log: ' . preg_replace('/^.*?\[perfbase\] /', '', $line);
    }
});
$app->run();
