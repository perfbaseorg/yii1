<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Buffer;

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\Yii1\Support\PerfbaseErrorHandler;

/**
 * Finished traces that wait for `yiic perfbase sync`.
 *
 * A trace is an array with `key` (how the store finds it again), `id`, `w`
 * (wire version), `v` (extension version), `t` (created at) and `payload`.
 */
abstract class TraceBuffer
{
    /** A claim that is not finished within this time is free again. */
    public const CLAIM_SECONDS = 120;

    public const BATCH_TRACES = 100;

    /** The ingest's limit on the whole body of a request. */
    public const BATCH_BYTES = 16777216;

    /** `PBB1`, before the first trace. */
    protected const BODY_BYTES = 4;

    /** The ingest refuses the whole request over a longer header. */
    private const HEADER_BYTES = 1024;

    /** Around each payload: two lengths of 4 bytes and the header. */
    private const FRAME_BYTES = self::HEADER_BYTES + 8;

    private static bool $unknownModeReported = false;

    private static int $fullLoggedAt = 0;

    /** Whether something was logged that the log routes may not have seen yet. */
    private static bool $unflushed = false;

    /** @var array<string, mixed> The normalised `sending` settings. */
    protected array $settings;

    private bool $debug;
    private bool $logErrors;

    /**
     * @param array<string, mixed> $settings
     */
    public function __construct(array $settings, bool $debug = false, bool $logErrors = true)
    {
        $this->settings = $settings;
        $this->debug = $debug;
        $this->logErrors = $logErrors;
    }

    /**
     * The store of the configured mode, or null when traces are sent at once.
     *
     * @param array<string, mixed> $config The component's configuration
     */
    public static function make(array $config, PerfbaseErrorHandler $errorHandler): ?self
    {
        $settings = is_array($config['sending'] ?? null) ? $config['sending'] : [];
        $mode = $settings['mode'] ?? 'sync';
        $debug = (bool) ($config['debug'] ?? false);
        $logErrors = (bool) ($config['log_errors'] ?? true);

        if ($mode === 'database') {
            return new DatabaseBuffer($settings, $debug, $logErrors);
        }

        if ($mode === 'file') {
            return new FileBuffer($settings, $debug, $logErrors);
        }

        if ($mode !== 'sync' && !self::$unknownModeReported) {
            self::$unknownModeReported = true;
            $errorHandler->handle(
                new PerfbaseException('unknown sending mode, using sync. Use sync, database or file.'),
                'sending'
            );
        }

        return null;
    }

    /**
     * Keep a trace for later. A full buffer drops it.
     */
    public function store(string $payload, string $extensionVersion, int $wireVersion): void
    {
        try {
            $this->isolated(function () use ($payload, $extensionVersion, $wireVersion): void {
                $limit = (float) ($this->settings['max_megabytes'] ?? 100) * 1048576;
                if ($this->cachedBytes() + strlen($payload) > $limit) {
                    $this->logFull();
                    return;
                }

                $this->write([
                    'id' => self::uuid(),
                    'w' => $wireVersion,
                    'v' => $extensionVersion,
                    't' => gmdate('Y-m-d\TH:i:s\Z'),
                ], $payload);
            });
        } catch (\Throwable $e) {
            if ($this->debug) {
                throw $e;
            }

            $this->log(sprintf('a trace could not be stored (%s).', self::reason($e)));
        }
    }

    /**
     * The header of a trace in a request, or null when the ingest could never read it.
     *
     * @param array<string, mixed> $trace
     */
    public static function header(array $trace): ?string
    {
        $header = json_encode(['id' => $trace['id'], 'w' => $trace['w'], 'v' => $trace['v'], 't' => $trace['t']]);

        return $header === false || strlen($header) > self::HEADER_BYTES ? null : $header;
    }

    /** What may be said about a failure: a database error, for one, quotes the whole trace. */
    public static function reason(\Throwable $e): string
    {
        return $e instanceof BufferException ? $e->getMessage() : get_class($e);
    }

    public function maxAgeSeconds(): int
    {
        return (int) ((float) ($this->settings['max_age_hours'] ?? 24) * 3600);
    }

    public function log(string $message): void
    {
        if ($this->logErrors) {
            \Yii::log('Perfbase: ' . $message, \CLogger::LEVEL_WARNING, 'perfbase');
            self::$unflushed = true;
        }
    }

    /**
     * Hand what was logged here to the log routes: their own turn at the end of
     * the request may already be over.
     */
    public static function flushLog(): void
    {
        if (self::$unflushed) {
            self::$unflushed = false;
            \Yii::getLogger()->flush(true);
        }
    }

    /** Add up the size again, so that requests see what was just sent. */
    public function renewCachedBytes(): void
    {
        try {
            $this->cache()->set($this->bytesKey(), $this->bytes(), 10);
        } catch (\Throwable $e) {
            // The cache only saves time.
        }
    }

    /** Run the storing of a trace so that its failure stays its own. */
    protected function isolated(\Closure $store): void
    {
        $store();
    }

    /** What a trace adds to the body of a request, at most. */
    protected static function bytesInRequest(int $payloadBytes): int
    {
        return $payloadBytes + self::FRAME_BYTES;
    }

    private function cachedBytes(): int
    {
        try {
            $cache = $this->cache();
            $bytes = $cache->get($this->bytesKey());
            if ($bytes === false) {
                $bytes = $this->bytes();
                $cache->set($this->bytesKey(), $bytes, 10);
            }

            return (int) $bytes;
        } catch (\Throwable $e) {
            return $this->bytes();
        }
    }

    /** The application's cache, or files of our own when it has none. */
    private function cache(): \ICache
    {
        $cache = \Yii::app()->getComponent('cache');
        if ($cache instanceof \ICache) {
            return $cache;
        }

        $cache = new \CFileCache();
        $cache->cachePath = \Yii::app()->getRuntimePath() . '/perfbase-cache';
        $cache->init();

        return $cache;
    }

    protected function bytesKey(): string
    {
        return 'perfbase-buffer-bytes-' . static::class;
    }

    private function logFull(): void
    {
        try {
            $due = $this->cache()->add('perfbase-buffer-full', true, 3600);
        } catch (\Throwable $e) {
            $due = time() - self::$fullLoggedAt >= 3600;
        }

        if ($due) {
            self::$fullLoggedAt = time();
            $this->log('the trace buffer is full, new traces are dropped. Is perfbase sync running?');
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param array{id: string, w: int, v: string, t: string} $header
     */
    abstract protected function write(array $header, string $payload): void;

    abstract public function count(): int;

    abstract public function bytes(): int;

    /** Where the traces wait, in words. */
    abstract public function location(): string;

    /** The payload of the trace that came last, left where it is. */
    abstract public function newest(): ?string;

    /**
     * Claim the oldest free traces for one request. Damaged ones are removed.
     *
     * @return array{traces: array<int, array<string, mixed>>, damaged: int}|null Null when nothing is free
     */
    abstract public function claim(string $token): ?array;

    /** Free again whatever is still claimed with this token. */
    abstract public function release(string $token): void;

    /** @param array<int, int|string> $keys */
    abstract public function delete(array $keys): void;

    /** Delete unclaimed traces older than the given time, return how many. */
    abstract public function expire(int $before): int;

    abstract public function clear(): int;
}
