<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Buffer;

use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\Yii1\Buffer\TraceBuffer;
use Perfbase\Yii1\PerfbaseComponent;
use Perfbase\Yii1\Tests\Fixtures\BufferComponent;
use Perfbase\Yii1\Tests\Fixtures\CollectingExtension;
use Perfbase\Yii1\Tests\Fixtures\QueuedHttpClient;
use Perfbase\Yii1\Tests\Fixtures\TestHttpRequest;
use Perfbase\Yii1\Tests\Fixtures\TestPerfbaseClientProvider;
use Perfbase\Yii1\Tests\Fixtures\TestUrlManager;
use Perfbase\Yii1\Tests\Fixtures\YiiState;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yii;

require_once dirname(__DIR__, 2) . '/migrations/m261229_000000_create_perfbase_traces.php';

/**
 * A real Yii 1.1 application with a buffer in a folder of its own.
 *
 * For MySQL and PostgreSQL set PERFBASE_TEST_MYSQL_HOST /
 * PERFBASE_TEST_PGSQL_HOST (database, user and password `perfbase`).
 */
abstract class BufferTestCase extends TestCase
{
    protected string $directory;
    protected string $ingest = '';
    protected int $port = 0;
    protected CollectingExtension $extension;
    protected QueuedHttpClient $sdkHttp;

    /** @var array<int, resource> */
    protected array $processes = [];

    private string $errorLog = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/perfbase-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/runtime', 0700, true);

        $this->errorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->directory . '/error.log');

        $this->extension = new CollectingExtension();
        $this->sdkHttp = new QueuedHttpClient([]);
        $config = Config::fromArray(['api_key' => 'test-key']);
        TestPerfbaseClientProvider::$client = new Perfbase($config, $this->extension, new ApiClient($config, $this->sdkHttp));
        TestPerfbaseClientProvider::$sharedExtension = $this->extension;

        $this->resetStatics();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }
        $this->processes = [];

        TestPerfbaseClientProvider::$client = null;
        TestPerfbaseClientProvider::$sharedExtension = null;
        $this->closeApplication();
        unset($_SERVER['argv']);
        $_SERVER['argv'] = ['phpunit'];
        ini_set('error_log', $this->errorLog);
        self::remove($this->directory);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function stores(): array
    {
        return ['database' => ['database'], 'file' => ['file']];
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['sync' => ['sync']] + self::stores();
    }

    /**
     * @param array<string, mixed>|null $sending The `sending` setting
     * @param array<string, mixed> $perfbase Other settings of the component
     * @param array<string, mixed> $components Other components
     */
    protected function boot(
        ?array $sending,
        array $perfbase = [],
        array $components = [],
        string $type = 'console'
    ): \CApplication {
        $this->closeApplication();
        Yii::setLogger(new \CLogger());

        $perfbase += [
            'class' => BufferComponent::class,
            'enabled' => true,
            'sample_rate' => 1.0,
            'api_key' => 'test-key',
            'sending' => $sending,
            'testUrl' => 'http://127.0.0.1:' . $this->port,
        ];
        // The package's own component has no such property.
        if ($perfbase['class'] !== BufferComponent::class) {
            unset($perfbase['testUrl']);
        }

        $config = [
            'basePath' => $this->directory,
            // The log before perfbase, as most applications have it.
            'preload' => ['log', 'perfbase'],
            'components' => $components + [
                'log' => [
                    'class' => 'CLogRouter',
                    'routes' => [['class' => 'CFileLogRoute', 'logFile' => 'test.messages']],
                ],
                'db' => ['class' => 'CDbConnection', 'connectionString' => 'sqlite:' . $this->directory . '/buffer.sqlite'],
                'cache' => ['class' => 'CFileCache'],
                'perfbase' => $perfbase,
            ],
        ];

        if ($type === 'web') {
            $config['components']['request'] = ['class' => TestHttpRequest::class];
            $config['components']['urlManager'] = ['class' => TestUrlManager::class, 'testRoute' => 'site/index'];

            return new \CWebApplication($config);
        }

        $_SERVER['argv'] = ['yiic'];

        return new \CConsoleApplication($config);
    }

    /** Boot and create the table. */
    protected function bootMode(string $mode): void
    {
        $this->boot(['mode' => $mode]);
        if ($mode === 'database') {
            $this->createTable();
        }
    }

    protected function createTable(): void
    {
        $migration = new \m261229_000000_create_perfbase_traces();
        $db = $migration->getDbConnection();
        $buffer = $this->component()->getBuffer();
        self::assertInstanceOf(\Perfbase\Yii1\Buffer\DatabaseBuffer::class, $buffer);
        $db->createCommand('DROP TABLE IF EXISTS ' . $db->quoteTableName($buffer->tableName()))->execute();

        ob_start();
        $migration->up();
        ob_end_clean();
        $db->getSchema()->refresh();
    }

    protected function app(): \CApplication
    {
        return Yii::app();
    }

    protected function db(): \CDbConnection
    {
        /** @var \CDbConnection $db */
        $db = $this->app()->getComponent('db');

        return $db;
    }

    protected function component(): PerfbaseComponent
    {
        /** @var PerfbaseComponent $component */
        $component = $this->app()->getComponent('perfbase');

        return $component;
    }

    protected function buffer(): TraceBuffer
    {
        $buffer = $this->component()->getBuffer();
        self::assertNotNull($buffer);

        return $buffer;
    }

    /** One profiled console command, as the events of a run make it. */
    protected function command(string $call, ?\Throwable $exception = null, string $route = 'test/index'): void
    {
        $app = $this->app();
        $_SERVER['argv'] = array_merge(['yiic'], explode('/', $route));
        $app->onBeginRequest(new \CEvent($app));
        $this->extension->call($call);
        if ($exception !== null) {
            // Yii raises it for any Throwable, whatever its doc comment says.
            $app->onException(new \CExceptionEvent($app, $exception)); // @phpstan-ignore argument.type
        }
        $app->onEndRequest(new \CEvent($app));
        $this->endAgain();
    }

    /** One profiled web request. */
    protected function request(string $call, ?\Throwable $exception = null): void
    {
        $app = $this->app();
        $app->onBeginRequest(new \CEvent($app));
        $this->extension->call($call);
        if ($exception !== null) {
            // Yii raises it for any Throwable, whatever its doc comment says.
            $app->onException(new \CExceptionEvent($app, $exception)); // @phpstan-ignore argument.type
        }
        $app->onEndRequest(new \CEvent($app));
        $this->endAgain();
    }

    /**
     * Yii raises onEndRequest once per application. Allow another run in the
     * same one, to show that the profiler keeps nothing from the run before.
     */
    private function endAgain(): void
    {
        $property = new \ReflectionProperty(\CApplication::class, '_ended');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($this->app(), false);
    }

    /**
     * Everything waiting, oldest first, without keeping it claimed.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function waiting(): array
    {
        $buffer = $this->buffer();
        $traces = [];
        while (($batch = $buffer->claim('looking')) !== null) {
            $traces = array_merge($traces, $batch['traces']);
        }
        $buffer->release('looking');

        return $traces;
    }

    /**
     * What the package logged: in Yii's log files and, for its older messages,
     * through error_log().
     *
     * @return array<int, string>
     */
    protected function logs(): array
    {
        return array_values(preg_grep('/Perfbase/', explode("\n", $this->allLogs())) ?: []);
    }

    /** Every line any part of the app logged. */
    protected function allLogs(): string
    {
        Yii::getLogger()->flush(true);
        $text = '';
        foreach ([$this->directory . '/runtime/test.messages', $this->directory . '/error.log'] as $file) {
            $text .= is_file($file) ? (string) file_get_contents($file) : '';
        }

        return $text;
    }

    protected function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }

    protected function startIngest(): void
    {
        $this->ingest = $this->directory . '/ingest';
        if (!is_dir($this->ingest)) {
            mkdir($this->ingest, 0700, true);
        }
        $this->port = $this->freePort();

        $this->processes[] = $this->start(
            [PHP_BINARY, '-d', 'post_max_size=0', '-d', 'memory_limit=256M', '-S', "127.0.0.1:$this->port", __DIR__ . '/../Fixtures/ingest.php'],
            ['INGEST_DIR' => $this->ingest],
            'ingest'
        );
        $this->waitFor(function (): bool {
            $socket = @fsockopen('127.0.0.1', $this->port);

            return $socket !== false && fclose($socket);
        });
    }

    /** @param array<string, mixed> $script */
    protected function answer(array $script): void
    {
        file_put_contents($this->ingest . '/script', json_encode($script));
    }

    /**
     * @param array<int, string> $command
     * @param array<string, string> $environment
     * @return resource
     */
    protected function start(array $command, array $environment, string $name)
    {
        $output = ['file', $this->directory . "/$name.log", 'a'];
        $process = proc_open(
            array_values($command),
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
            null,
            $environment + getenv()
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start a process');
        }

        return $process;
    }

    /** @param resource $process */
    protected function finish($process): int
    {
        $code = -1;
        $this->waitFor(function () use ($process, &$code): bool {
            // A list of keys and values, so that static analysis on every PHP version agrees.
            $status = iterator_to_array(new \ArrayIterator((array) proc_get_status($process)));
            $code = (int) ($status['exitcode'] ?? -1);

            return empty($status['running']);
        });

        return $code;
    }

    protected function waitFor(callable $condition): void
    {
        $until = microtime(true) + 90;
        while (!$condition()) {
            if (microtime(true) > $until) {
                $logs = '';
                foreach (glob($this->directory . '/*.log') ?: [] as $log) {
                    $logs .= file_get_contents($log);
                }
                self::fail('Timed out. ' . substr($logs, -2000));
            }
            usleep(20000);
        }
    }

    /** @return array<int, array<string, mixed>> */
    protected function requests(): array
    {
        clearstatcache();
        $requests = [];
        foreach (glob($this->ingest . '/request-*.json') ?: [] as $file) {
            $request = json_decode((string) file_get_contents($file), true);
            if (is_array($request)) {
                $requests[] = $request;
            }
        }

        return $requests;
    }

    /** @return array<int, string> */
    protected function files(): array
    {
        clearstatcache();

        return glob($this->directory . '/runtime/perfbase/*.trace*') ?: [];
    }

    protected function resetStatics(): void
    {
        foreach (['unknownModeReported' => false, 'fullLoggedAt' => 0, 'unflushed' => false] as $name => $value) {
            $property = new \ReflectionProperty(TraceBuffer::class, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue(null, $value);
        }
    }

    private function closeApplication(): void
    {
        $app = Yii::app();
        if ($app === null) {
            return;
        }

        $db = $app->getComponent('db', false);
        if ($db instanceof \CDbConnection) {
            $db->setActive(false);
        }
        restore_error_handler();
        restore_exception_handler();
        YiiState::resetApplication();
    }

    private static function remove(string $path): void
    {
        if (is_dir($path)) {
            @chmod($path, 0700);
            foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }
}
