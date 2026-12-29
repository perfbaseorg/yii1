<?php

declare(strict_types=1);

namespace Perfbase\Yii1;

use Perfbase\Yii1\Buffer\TraceBuffer;
use Perfbase\Yii1\Lifecycle\ConsoleCommandLifecycle;
use Perfbase\Yii1\Lifecycle\CronCommandLifecycle;
use Perfbase\Yii1\Lifecycle\HttpRequestLifecycle;
use Perfbase\Yii1\Profiling\AbstractProfiler;
use Perfbase\Yii1\Support\FilterMatcher;

class PerfbaseBootstrap
{
    private PerfbaseComponent $component;
    private ?AbstractProfiler $activeLifecycle = null;
    private bool $bootstrapped = false;
    private bool $consoleFailure = false;
    private ?int $httpStatusCode = null;

    public function __construct(PerfbaseComponent $component)
    {
        $this->component = $component;
    }

    public function bootstrap(\CApplication $app): void
    {
        if ($this->bootstrapped) {
            return;
        }

        $this->bootstrapped = true;

        if ($app instanceof \CConsoleApplication) {
            $this->registerCommand($app);
        }

        $app->attachEventHandler('onBeginRequest', [$this, 'handleBeginRequest']);
        $app->attachEventHandler('onEndRequest', [$this, 'handleEndRequest']);
        $app->attachEventHandler('onException', [$this, 'handleException']);
        $app->attachEventHandler('onError', [$this, 'handleError']);
    }

    public function handleBeginRequest(\CEvent $event): void
    {
        if ($this->activeLifecycle !== null) {
            return;
        }

        $this->consoleFailure = false;
        $this->httpStatusCode = null;

        $app = $event->sender;
        if (!$app instanceof \CApplication) {
            return;
        }

        try {
            if ($app instanceof \CWebApplication) {
                $this->activeLifecycle = new HttpRequestLifecycle($app, $this->resolveWebRoute($app), $this->component);
            } elseif ($app instanceof \CConsoleApplication) {
                $command = $this->resolveConsoleCommand();
                if ($this->isOwnCommand($app, $command)) {
                    return;
                }
                if ($this->isCronCommand($command)) {
                    $this->activeLifecycle = new CronCommandLifecycle($command, $this->component);
                } else {
                    $this->activeLifecycle = new ConsoleCommandLifecycle($command, $this->component);
                }
            } else {
                return;
            }

            $this->activeLifecycle->startProfiling();
        } catch (\Throwable $throwable) {
            $this->activeLifecycle = null;
            $this->component->getErrorHandler()->handle($throwable, 'yii1_begin_request');
        }
    }

    public function handleException(\CExceptionEvent $event): void
    {
        if ($this->activeLifecycle === null) {
            return;
        }

        try {
            $exception = $event->exception;
            $this->activeLifecycle->setException($exception);

            if ($exception instanceof \CHttpException && $this->activeLifecycle instanceof HttpRequestLifecycle) {
                $this->httpStatusCode = (int) $exception->statusCode;
            }

            if ($this->activeLifecycle instanceof ConsoleCommandLifecycle || $this->activeLifecycle instanceof CronCommandLifecycle) {
                $this->consoleFailure = true;
                $this->activeLifecycle->setExitCode(1);
            }
        } catch (\Throwable $throwable) {
            $this->component->getErrorHandler()->handle($throwable, 'yii1_exception');
        }
    }

    public function handleError(\CErrorEvent $event): void
    {
        if ($this->activeLifecycle === null) {
            return;
        }

        try {
            // A PHP error has no exception object, and its message stays out of the trace.
            $this->activeLifecycle->setException(new \ErrorException());

            if ($this->activeLifecycle instanceof HttpRequestLifecycle) {
                $this->httpStatusCode = 500;
            }

            if ($this->activeLifecycle instanceof ConsoleCommandLifecycle || $this->activeLifecycle instanceof CronCommandLifecycle) {
                $this->consoleFailure = true;
                $this->activeLifecycle->setExitCode(1);
            }
        } catch (\Throwable $throwable) {
            $this->component->getErrorHandler()->handle($throwable, 'yii1_error');
        }
    }

    public function handleEndRequest(\CEvent $event): void
    {
        if ($this->activeLifecycle === null) {
            return;
        }

        $lifecycle = $this->activeLifecycle;

        try {
            try {
                if ($lifecycle instanceof HttpRequestLifecycle) {
                    $lifecycle->setResponseStatusCode($this->resolveHttpStatusCode());
                } elseif ($lifecycle instanceof ConsoleCommandLifecycle || $lifecycle instanceof CronCommandLifecycle) {
                    $lifecycle->setExitCode($this->consoleFailure ? 1 : 0);
                }
            } finally {
                $lifecycle->stopProfiling();
                TraceBuffer::flushLog();
            }
        } catch (\Throwable $throwable) {
            $this->component->getErrorHandler()->handle($throwable, 'yii1_end_request');
        } finally {
            $this->activeLifecycle = null;
            $this->consoleFailure = false;
            $this->httpStatusCode = null;
        }
    }

    /**
     * `yiic perfbase sync` and `perfbase clear`, and the alias `perfbase` for
     * the package's folder, so that `yiic migrate` finds the migration.
     */
    private function registerCommand(\CConsoleApplication $app): void
    {
        if (\Yii::getPathOfAlias('perfbase') === false) {
            \Yii::setPathOfAlias('perfbase', dirname(__DIR__));
        }

        if (!isset($app->commandMap['perfbase'])) {
            $app->commandMap['perfbase'] = ['class' => PerfbaseCommand::class];
        }
    }

    /** Sending would make a new trace each time, so no setting can include it. */
    private function isOwnCommand(\CConsoleApplication $app, string $command): bool
    {
        $name = explode('/', $command)[0];
        $mapped = $app->commandMap[$name] ?? null;
        $class = is_array($mapped) ? ($mapped['class'] ?? null) : $mapped;

        return is_string($class) && is_a($class, PerfbaseCommand::class, true);
    }

    private function resolveWebRoute(\CWebApplication $app): string
    {
        try {
            return (string) $app->getUrlManager()->parseUrl($app->getRequest());
        } catch (\Throwable $throwable) {
            return $this->requestPath($app->getRequest());
        }
    }

    private function requestPath(\CHttpRequest $request): string
    {
        $urlPath = parse_url((string) $request->getUrl(), PHP_URL_PATH);
        if (is_string($urlPath) && $urlPath !== '') {
            return $urlPath;
        }

        $requestUri = $request->getRequestUri();
        $requestUriPath = parse_url((string) $requestUri, PHP_URL_PATH);
        if (is_string($requestUriPath) && $requestUriPath !== '') {
            return $requestUriPath;
        }

        return (string) $request->getPathInfo();
    }

    private function resolveConsoleCommand(): string
    {
        $argv = $_SERVER['argv'] ?? [];
        if (!is_array($argv)) {
            return 'unknown';
        }

        $parts = [];
        foreach (array_slice($argv, 1) as $arg) {
            if (!is_string($arg) || $arg === '' || strncmp($arg, '-', 1) === 0) {
                continue;
            }

            $parts[] = $arg;
            if (count($parts) === 2) {
                break;
            }
        }

        if ($parts === []) {
            return 'unknown';
        }

        return implode('/', $parts);
    }

    private function isCronCommand(string $command): bool
    {
        $config = $this->component->getConfig();
        $include = $config['include']['cron'] ?? [];
        $exclude = $config['exclude']['cron'] ?? [];

        if (!is_array($include) || $include === []) {
            return false;
        }

        $parts = explode('/', trim($command, '/'));
        $components = array_values(array_unique([
            trim($command, '/'),
            $parts[0],
        ]));

        return FilterMatcher::passesFilters(
            $components,
            array_values(array_filter($include, 'is_string')),
            is_array($exclude) ? array_values(array_filter($exclude, 'is_string')) : []
        );
    }

    private function resolveHttpStatusCode(): int
    {
        if ($this->httpStatusCode !== null) {
            return $this->httpStatusCode;
        }

        $status = http_response_code();
        if (is_int($status) && $status > 0) {
            return $status;
        }

        return 200;
    }
}
