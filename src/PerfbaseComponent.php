<?php

declare(strict_types=1);

namespace Perfbase\Yii1;

use Perfbase\SDK\FeatureFlags;
use Perfbase\Yii1\Buffer\Sender;
use Perfbase\Yii1\Buffer\TraceBuffer;
use Perfbase\Yii1\Support\ConfigNormalizer;
use Perfbase\Yii1\Support\PerfbaseClientProvider;
use Perfbase\Yii1\Support\PerfbaseErrorHandler;

class PerfbaseComponent extends \CApplicationComponent
{
    public const DEFAULT_API_URL = 'https://ingress.perfbase.cloud';

    /**
     * Long-running / interactive console commands. Profiling them would keep a
     * single trace open for the life of the process.
     */
    public const DEFAULT_CONSOLE_EXCLUDES = ['shell'];

    // Config properties are intentionally untyped: Yii assigns component config
    // verbatim, so values read from environment variables arrive as strings (or
    // null / false), which would be a TypeError on a typed property. They are
    // normalised in getConfig().

    /** @var bool|int|string|null */
    public $enabled = false;
    /** @var bool|int|string|null */
    public $debug = false;
    /** @var bool|int|string|null */
    public $log_errors = true;
    /** @var string|null */
    public $api_key = '';
    /** @var string|null */
    public $api_url = self::DEFAULT_API_URL;
    /** @var float|int|string */
    public $sample_rate = 0.1;
    /** @var array<int, int|string>|null */
    public $profile_http_status_codes = null;
    /** @var int|string|null */
    public $timeout = 10;
    /** @var string|null */
    public $proxy = null;
    /** @var int|string|null */
    public $flags = FeatureFlags::DefaultFlags;
    /** @var int|string|null */
    public $app_version = '';

    /** @var array<string, mixed>|null */
    public $include = [
        'http' => ['*'],
        'console' => ['*'],
        'cron' => [],
    ];

    /**
     * When a context key is missing, its defaults apply, so overriding only
     * `exclude.http` keeps the long-running console commands excluded.
     *
     * @var array<string, mixed>|null
     */
    public $exclude = [
        'http' => [],
        'console' => self::DEFAULT_CONSOLE_EXCLUDES,
        'cron' => [],
    ];

    /**
     * When and how finished traces are sent. `mode`: `sync` sends each trace as
     * soon as it is finished; `database` and `file` keep it for
     * `yiic perfbase sync`. A fuller buffer than `max_megabytes` drops new
     * traces, traces older than `max_age_hours` are deleted unsent. Keys that
     * are left out keep their defaults.
     *
     * @var array<string, mixed>|null
     */
    public $sending = [
        'mode' => 'sync',
        'max_megabytes' => 100,
        'max_age_hours' => 24,
        'database' => ['connection' => 'db', 'table' => '{{perfbase_traces}}'],
        // Without a path: `perfbase` in the application's runtime folder.
        'file' => ['path' => null],
    ];

    /** @var self|null The component last initialised, for the command and the migration. */
    private static ?self $current = null;

    private ?PerfbaseClientProvider $clientProvider = null;
    private ?PerfbaseErrorHandler $errorHandler = null;
    private ?PerfbaseBootstrap $bootstrapper = null;

    public function init(): void
    {
        parent::init();

        $app = \Yii::app();
        $this->hydrateEnabledFlag($app);
        $this->bootstrap($app);
    }

    public function bootstrap(\CApplication $app): void
    {
        self::$current = $this;
        $this->getBootstrapper()->bootstrap($app);
    }

    /** @internal */
    public static function current(): ?self
    {
        return self::$current;
    }

    /**
     * Where traces wait for `yiic perfbase sync`, or null when they are sent at once.
     */
    public function getBuffer(): ?TraceBuffer
    {
        return TraceBuffer::make($this->getConfig(), $this->getErrorHandler());
    }

    /**
     * @internal For `perfbase show`.
     * @param array<int, string> $args
     */
    public function asOwnRun(\CConsoleCommandRunner $runner, array $args): int
    {
        return $this->getBootstrapper()->asOwnRun($runner, $args);
    }

    public function createSender(TraceBuffer $buffer): Sender
    {
        $config = $this->getClientProvider()->createSdkConfig();

        return new Sender(
            $buffer,
            $config->getApiUrl(),
            (string) $config->getApiKey(),
            $config->getTimeout(),
            $config->getProxy()
        );
    }

    public function getClientProvider(): PerfbaseClientProvider
    {
        if ($this->clientProvider === null) {
            $this->clientProvider = $this->createClientProvider();
        }

        return $this->clientProvider;
    }

    public function getErrorHandler(): PerfbaseErrorHandler
    {
        if ($this->errorHandler === null) {
            $this->errorHandler = $this->createErrorHandler();
        }

        return $this->errorHandler;
    }

    public function getEnvironment(): string
    {
        if (defined('YII_ENV')) {
            return (string) YII_ENV;
        }

        return 'production';
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        $profileHttpStatusCodes = $this->profile_http_status_codes === null
            ? [...range(200, 299), ...range(500, 599)]
            : $this->normalizeStatusCodes($this->profile_http_status_codes);

        $include = is_array($this->include) ? $this->include : [];
        $exclude = is_array($this->exclude) ? $this->exclude : [];

        return [
            'enabled' => ConfigNormalizer::bool($this->enabled, false),
            'debug' => ConfigNormalizer::bool($this->debug, false),
            'log_errors' => ConfigNormalizer::bool($this->log_errors, true),
            'api_key' => ConfigNormalizer::string($this->api_key),
            'api_url' => ConfigNormalizer::string($this->api_url, self::DEFAULT_API_URL),
            'sample_rate' => $this->sample_rate,
            'profile_http_status_codes' => $profileHttpStatusCodes,
            'timeout' => ConfigNormalizer::int($this->timeout, 10),
            'proxy' => ConfigNormalizer::stringOrNull($this->proxy),
            'flags' => ConfigNormalizer::int($this->flags, FeatureFlags::DefaultFlags),
            'app_version' => ConfigNormalizer::string($this->app_version),
            'sending' => $this->normalizeSending($this->sending),
            'include' => [
                'http' => $this->normalizeFilters($include['http'] ?? ['*']),
                'console' => $this->normalizeFilters($include['console'] ?? ['*']),
                'cron' => $this->normalizeFilters($include['cron'] ?? []),
            ],
            'exclude' => [
                'http' => $this->normalizeFilters($exclude['http'] ?? []),
                'console' => $this->normalizeFilters($exclude['console'] ?? self::DEFAULT_CONSOLE_EXCLUDES),
                'cron' => $this->normalizeFilters($exclude['cron'] ?? []),
            ],
        ];
    }

    protected function createClientProvider(): PerfbaseClientProvider
    {
        return new PerfbaseClientProvider($this->getConfig(), $this->getErrorHandler());
    }

    protected function createErrorHandler(): PerfbaseErrorHandler
    {
        return new PerfbaseErrorHandler(
            ConfigNormalizer::bool($this->debug, false),
            ConfigNormalizer::bool($this->log_errors, true)
        );
    }

    private function getBootstrapper(): PerfbaseBootstrap
    {
        if ($this->bootstrapper === null) {
            $this->bootstrapper = new PerfbaseBootstrap($this);
        }

        return $this->bootstrapper;
    }

    /**
     * @param mixed $sending
     * @return array<string, mixed>
     */
    private function normalizeSending($sending): array
    {
        $given = is_array($sending) ? $sending : [];
        $database = is_array($given['database'] ?? null) ? $given['database'] : [];
        $file = is_array($given['file'] ?? null) ? $given['file'] : [];

        $mode = $sending === null || is_array($sending)
            ? ConfigNormalizer::string($given['mode'] ?? null, 'sync')
            : 'invalid';

        $number = static function ($value, int $default): float {
            return is_numeric($value) && $value > 0 ? (float) $value : (float) $default;
        };

        return [
            'mode' => $mode,
            'max_megabytes' => $number($given['max_megabytes'] ?? null, 100),
            'max_age_hours' => $number($given['max_age_hours'] ?? null, 24),
            'connection' => is_object($database['connection'] ?? null)
                ? $database['connection']
                : ConfigNormalizer::string($database['connection'] ?? null, 'db'),
            'table' => ConfigNormalizer::string($database['table'] ?? null, '{{perfbase_traces}}'),
            'path' => ConfigNormalizer::string($file['path'] ?? null),
        ];
    }

    /**
     * @param mixed $filters
     * @return array<int, string>
     */
    private function normalizeFilters($filters): array
    {
        if (!is_array($filters)) {
            return [];
        }

        return array_values(array_filter($filters, static function ($filter): bool {
            return is_string($filter) && $filter !== '';
        }));
    }

    /**
     * @param mixed $statusCodes
     * @return array<int, int>
     */
    private function normalizeStatusCodes($statusCodes): array
    {
        if (!is_array($statusCodes)) {
            return [];
        }

        $normalized = [];

        foreach ($statusCodes as $statusCode) {
            if (is_int($statusCode)) {
                $normalized[] = $statusCode;
                continue;
            }

            if (is_string($statusCode) && ctype_digit($statusCode)) {
                $normalized[] = (int) $statusCode;
            }
        }

        return array_values(array_unique($normalized));
    }

    private function hydrateEnabledFlag(\CApplication $app): void
    {
        $config = $this->resolveRawComponentConfig($app);
        if (array_key_exists('enabled', $config)) {
            $this->enabled = ConfigNormalizer::bool($config['enabled'], false);
        }
    }

    /**
     * Yii 1.1 reserves `enabled` in component config to control lazy loading,
     * so we have to read the original raw component config to preserve the
     * Perfbase config contract.
     *
     * @return array<string, mixed>
     */
    private function resolveRawComponentConfig(\CApplication $app): array
    {
        $moduleReflection = new \ReflectionClass(\CModule::class);
        $property = $moduleReflection->getProperty('_componentConfig');
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $configs = $property->getValue($app);

        if (!is_array($configs)) {
            return [];
        }

        foreach ($configs as $config) {
            if (!is_array($config)) {
                continue;
            }

            $configuredClass = $config['class'] ?? null;
            if (!is_string($configuredClass) || !class_exists($configuredClass)) {
                continue;
            }

            if ($configuredClass === self::class || is_subclass_of($configuredClass, self::class)) {
                return $config;
            }
        }

        return [];
    }
}
