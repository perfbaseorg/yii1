<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Profiling;

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\SDK\Perfbase;
use Perfbase\Yii1\Buffer\TraceBuffer;
use Perfbase\Yii1\Support\PerfbaseClientProvider;
use Perfbase\Yii1\Support\PerfbaseErrorHandler;

abstract class AbstractProfiler
{
    protected PerfbaseClientProvider $clientProvider;
    protected PerfbaseErrorHandler $errorHandler;

    /** @var array<string, mixed> */
    protected array $config;

    /** @var array<string, string> */
    protected array $attributes = [];

    protected string $environment;
    protected string $appVersion;
    protected string $spanName;

    private ?Perfbase $client = null;
    private bool $started = false;

    /**
     * The profiler that owns the running trace. The extension holds one trace
     * per process, so only one profiler at a time may stop, send or reset it.
     *
     * @var \WeakReference<self>|null
     */
    private static ?\WeakReference $owner = null;

    /** @var array<int, string>|null The traces of capture() while it runs. */
    private static ?array $captured = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        string $spanName,
        PerfbaseClientProvider $clientProvider,
        PerfbaseErrorHandler $errorHandler,
        array $config,
        string $environment,
        string $appVersion
    ) {
        $this->spanName = $spanName;
        $this->clientProvider = $clientProvider;
        $this->errorHandler = $errorHandler;
        $this->config = $config;
        $this->environment = $environment;
        $this->appVersion = $appVersion;
    }

    public function startProfiling(): void
    {
        // A profiler nested in a running one is part of that trace.
        if ($this->started || (self::$owner !== null && self::$owner->get() !== null)) {
            return;
        }

        $spanStarted = false;

        try {
            $this->client = $this->clientProvider->getClient();
            if ($this->client === null) {
                return;
            }

            if ((self::$captured === null && !$this->passesSampleRateCheck()) || !$this->shouldProfile()) {
                return;
            }

            if (!$this->client->isExtensionAvailable()) {
                return;
            }

            $spanStarted = true;
            $this->client->startTraceSpan($this->spanName);
            $this->setDefaultAttributes();
            $this->started = true;
            self::$owner = \WeakReference::create($this);
        } catch (\Throwable $throwable) {
            $this->started = false;
            if ($spanStarted) {
                $this->discardTrace();
            }
            $this->errorHandler->handle($throwable, 'start_profiling');
        }
    }

    public function stopProfiling(): void
    {
        $client = $this->client;
        if (!$this->started || $client === null) {
            return;
        }

        // The SDK resets by itself after a successful upload, as does taking the trace to keep it.
        $sent = false;

        try {
            try {
                $this->collectFinalAttributes();
            } catch (\Throwable $throwable) {
                $this->errorHandler->handle($throwable, 'collect_attributes');
            }

            foreach ($this->attributes as $key => $value) {
                $client->setAttribute($key, $value);
            }

            if (!$client->stopTraceSpan($this->spanName)) {
                return;
            }

            if (!$this->shouldSubmitTrace()) {
                return;
            }

            if (self::$captured !== null) {
                self::$captured[] = $this->takeTrace($client)['payload'];
                return;
            }

            $buffer = TraceBuffer::make($this->config, $this->errorHandler);
            if ($buffer !== null) {
                $trace = $this->takeTrace($client);
                $buffer->store($trace['payload'], $trace['version'], $trace['wire']);
                return;
            }

            $result = $client->submitTrace();
            $sent = $result->isSuccess();
            if (!$sent) {
                $this->errorHandler->handle(
                    new \RuntimeException(sprintf(
                        'Trace submission failed (%s): %s',
                        $result->getStatus(),
                        $result->getMessage()
                    )),
                    'submit_trace'
                );
            }
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'stop_profiling');
        } finally {
            $this->started = false;
            $this->attributes = [];
            self::$owner = null;
            if (!$sent) {
                $this->discardTrace();
            }
        }
    }

    /**
     * Run something and return its traces instead of sending them. Nothing is
     * left out by the sample rate.
     *
     * @internal
     * @return array<int, string>
     */
    public static function capture(callable $run): array
    {
        self::$captured = [];

        try {
            $run();

            return self::$captured ?? [];
        } finally {
            self::$captured = null;
        }
    }

    /**
     * Take the finished trace from the extension.
     *
     * @return array{payload: string, version: string, wire: int}
     */
    private function takeTrace(Perfbase $client): array
    {
        $extension = $this->clientProvider->getExtension();

        try {
            // As submitTrace() does, so that both ways record the same.
            $client->setAttribute('feature_flags', (string) $extension->getFlags());
            $payload = $client->getTraceData();
            $version = $extension->getVersion();
            $wireVersion = $extension->getWireVersion();
        } finally {
            $client->reset();
        }

        if ($payload === '' || $version === '' || $wireVersion <= 0) {
            throw new PerfbaseException('Extension returned no usable trace');
        }

        return ['payload' => $payload, 'version' => $version, 'wire' => $wireVersion];
    }

    /**
     * Drops whatever the extension still holds, so that nothing of this run
     * ends up in the next trace.
     */
    private function discardTrace(): void
    {
        if ($this->client === null) {
            return;
        }

        try {
            $this->client->reset();
        } catch (\Throwable $throwable) {
            $this->errorHandler->handle($throwable, 'reset_trace');
        }
    }

    public function setAttribute(string $key, string $value): void
    {
        $this->attributes[$key] = $value;
    }

    /**
     * @param array<string, string> $attributes
     */
    public function setAttributes(array $attributes): void
    {
        foreach ($attributes as $key => $value) {
            $this->setAttribute($key, $value);
        }
    }

    /**
     * Records the class name only: messages can hold personal data, tokens and
     * SQL values.
     */
    public function setException(\Throwable $throwable): void
    {
        // An anonymous class name carries a NUL byte and a file path.
        $this->setAttribute('exception', explode("\0", get_class($throwable))[0]);
    }

    public function setExitCode(int $exitCode): void
    {
        $this->setAttribute('exit_code', (string) $exitCode);
    }

    public function hasStarted(): bool
    {
        return $this->started;
    }

    protected function setDefaultAttributes(): void
    {
        $this->setAttributes([
            'hostname' => gethostname() ?: '',
            'environment' => $this->environment,
            'app_version' => $this->appVersion,
            'php_version' => phpversion() ?: '',
        ]);
    }

    protected function passesSampleRateCheck(): bool
    {
        $sampleRate = $this->config['sample_rate'] ?? 0.1;

        if (!is_numeric($sampleRate)) {
            throw new \RuntimeException('Configured perfbase sample_rate must be numeric.');
        }

        $sampleRate = (float) $sampleRate;

        if ($sampleRate < 0.0 || $sampleRate > 1.0) {
            throw new \RuntimeException('Configured perfbase sample_rate must be between 0.0 and 1.0.');
        }

        if ($sampleRate === 1.0) {
            return true;
        }

        if ($sampleRate === 0.0) {
            return false;
        }

        return (mt_rand() / mt_getrandmax()) <= $sampleRate;
    }

    /**
     * Called once, just before the span is stopped, for attributes that are
     * only known (or only safe to read) at the end of the request.
     */
    protected function collectFinalAttributes(): void
    {
    }

    abstract protected function shouldProfile(): bool;

    protected function shouldSubmitTrace(): bool
    {
        return true;
    }
}
