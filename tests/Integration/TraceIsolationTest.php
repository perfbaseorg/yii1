<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Integration;

use Perfbase\SDK\Config;
use Perfbase\SDK\Http\ApiClient;
use Perfbase\SDK\Perfbase;
use Perfbase\SDK\SubmitResult;
use Perfbase\Yii1\Support\PerfbaseClientProvider;
use Perfbase\Yii1\Support\PerfbaseErrorHandler;
use Perfbase\Yii1\Tests\Fixtures\CollectingExtension;
use Perfbase\Yii1\Tests\Fixtures\QueuedHttpClient;
use Perfbase\Yii1\Tests\Fixtures\TestPerfbaseClientProvider;
use Perfbase\Yii1\Tests\Fixtures\TestPerfbaseComponent;
use Perfbase\Yii1\Tests\Fixtures\TestProfiler;
use Perfbase\Yii1\Tests\Fixtures\YiiState;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real SDK client against an extension that keeps everything until
 * it is reset.
 */
class TraceIsolationTest extends TestCase
{
    private CollectingExtension $extension;

    /** @var array<int, string> */
    private array $argv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->argv = $_SERVER['argv'] ?? [];
        $this->extension = new CollectingExtension();
        // Yii refuses to build a console application without it.
        $_SERVER['argv'] = ['yiic'];
    }

    protected function tearDown(): void
    {
        TestPerfbaseClientProvider::$client = null;
        YiiState::resetApplication();
        $_SERVER['argv'] = $this->argv;
        parent::tearDown();
    }

    public function test_refused_upload_leaves_nothing_for_the_next_trace(): void
    {
        $this->assertSecondTraceIsClean(SubmitResult::retryableFailure(429, 'slow down'));
    }

    public function test_throwing_upload_leaves_nothing_for_the_next_trace(): void
    {
        $this->assertSecondTraceIsClean(new \RuntimeException('connection lost'));
    }

    public function test_exception_attribute_holds_the_class_name_only(): void
    {
        $http = $this->useClient([]);
        $app = $this->startJob('first');
        $app->onException(new \CExceptionEvent($app, new \CException('markerA1@example.test tok_markerB2')));
        $app->onEndRequest(new \CEvent($app));

        $app = $this->startJob('second');
        $app->onError(new \CErrorEvent($app, (string) E_WARNING, 'markerC3@example.test', __FILE__, __LINE__));
        $app->onEndRequest(new \CEvent($app));

        self::assertCount(2, $http->bodies);
        self::assertStringNotContainsString('marker', implode('', $http->bodies));
        self::assertSame('CException', $this->attributes($http->bodies[0])['exception']);
        self::assertSame('ErrorException', $this->attributes($http->bodies[1])['exception']);
    }

    public function test_failing_attribute_leaves_nothing_behind(): void
    {
        $this->useClient([]);
        $this->extension->failingAttribute = 'exit_code';

        $app = $this->startJob('first');
        $this->extension->call('first_job_call');
        $app->onEndRequest(new \CEvent($app));

        self::assertSame([], $this->extension->calls);
        self::assertSame([], $this->extension->attributes);
    }

    public function test_failed_start_leaves_nothing_behind(): void
    {
        $profiler = new class ($this->provider(), new PerfbaseErrorHandler(false, false), ['sample_rate' => 1.0]) extends TestProfiler {
            protected function setDefaultAttributes(): void
            {
                throw new \RuntimeException('no host');
            }
        };
        $this->extension->call('left_over_call');

        $profiler->startProfiling();

        self::assertFalse($profiler->hasStarted());
        self::assertSame([], $this->extension->calls);
    }

    public function test_nested_profiler_does_not_wipe_the_running_one(): void
    {
        $http = new QueuedHttpClient([]);
        $provider = $this->provider($http);
        $handler = new PerfbaseErrorHandler(false, false);
        $outer = new TestProfiler($provider, $handler, ['sample_rate' => 1.0]);
        $inner = new TestProfiler($provider, $handler, ['sample_rate' => 1.0]);

        $outer->startProfiling();
        $this->extension->call('outer_call');
        $inner->startProfiling();
        $this->extension->call('inner_call');
        $inner->stopProfiling();

        self::assertSame(['outer_call', 'inner_call'], $this->extension->calls);
        self::assertSame([], $http->bodies);

        $outer->stopProfiling();

        self::assertCount(1, $http->bodies);
        self::assertSame([], $this->extension->calls);
    }

    /**
     * @param SubmitResult|\Throwable $firstOutcome
     */
    private function assertSecondTraceIsClean($firstOutcome): void
    {
        $http = $this->useClient([$firstOutcome, SubmitResult::success()]);
        $app = $this->startJob('first');
        $this->extension->call('first_job_call');
        $app->onException(new \CExceptionEvent($app, new \CException('first failed')));
        $app->onEndRequest(new \CEvent($app));

        $app = $this->startJob('second');
        $this->extension->call('second_job_call');
        $app->onEndRequest(new \CEvent($app));

        self::assertCount(2, $http->bodies);
        $second = json_decode($http->bodies[1], true);
        self::assertIsArray($second);
        self::assertSame(['second_job_call'], $second['calls']);
        self::assertSame('second/job', $second['attributes']['action']);
        self::assertArrayNotHasKey('exception', $second['attributes']);
    }

    /**
     * @return array<string, string>
     */
    private function attributes(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        return $decoded['attributes'];
    }

    /**
     * @param array<int, SubmitResult|\Throwable> $outcomes
     */
    private function useClient(array $outcomes): QueuedHttpClient
    {
        $http = new QueuedHttpClient($outcomes);
        TestPerfbaseClientProvider::$client = $this->client($http);

        return $http;
    }

    private function client(QueuedHttpClient $http): Perfbase
    {
        $config = Config::fromArray(['api_key' => 'test-key']);

        return new Perfbase($config, $this->extension, new ApiClient($config, $http));
    }

    private function provider(?QueuedHttpClient $http = null): PerfbaseClientProvider
    {
        $client = $this->client($http ?? new QueuedHttpClient([]));

        return new PerfbaseClientProvider(
            ['api_key' => 'test-key'],
            new PerfbaseErrorHandler(false, false),
            static function () use ($client): Perfbase {
                return $client;
            }
        );
    }

    /**
     * Yii ends an application only once, so every job gets its own; the SDK
     * client is shared, as in a long-running process.
     */
    private function startJob(string $job): \CConsoleApplication
    {
        YiiState::resetApplication();
        $_SERVER['argv'] = ['yiic', $job, 'job'];
        $app = $this->createApplication();
        $app->onBeginRequest(new \CEvent($app));

        return $app;
    }

    private function createApplication(): \CConsoleApplication
    {
        return new \CConsoleApplication([
            'basePath' => dirname(__DIR__, 2),
            'preload' => ['perfbase'],
            'components' => [
                'perfbase' => [
                    'class' => TestPerfbaseComponent::class,
                    'enabled' => true,
                    'sample_rate' => 1.0,
                    'api_key' => 'test-key',
                    'log_errors' => false,
                ],
            ],
        ]);
    }
}
