<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Support;

use Perfbase\SDK\Config;
use Perfbase\SDK\Extension\ExtensionInterface;
use Perfbase\SDK\Extension\PerfbaseExtension;
use Perfbase\SDK\FeatureFlags;
use Perfbase\SDK\Perfbase;

class PerfbaseClientProvider
{
    /** @var array<string, mixed> */
    private array $config;

    private PerfbaseErrorHandler $errorHandler;

    /** @var callable */
    private $clientFactory;

    private ?Perfbase $client = null;
    private ?ExtensionInterface $extension = null;
    private bool $initialized = false;

    /**
     * @param array<string, mixed> $config
     * @param callable|null $clientFactory
     */
    public function __construct(array $config, PerfbaseErrorHandler $errorHandler, $clientFactory = null)
    {
        $this->config = $config;
        $this->errorHandler = $errorHandler;
        $this->clientFactory = $clientFactory ?? static function (Config $config): Perfbase {
            return new Perfbase($config);
        };
    }

    public function getClient(): ?Perfbase
    {
        if ($this->initialized) {
            return $this->client;
        }

        $this->initialized = true;

        try {
            $sdkConfig = $this->createSdkConfig();

            $factory = $this->clientFactory;
            $client = $factory($sdkConfig);

            if (!$client instanceof Perfbase) {
                throw new \RuntimeException('Perfbase client factory must return a Perfbase instance.');
            }

            $this->client = $client;
        } catch (\Throwable $throwable) {
            $this->client = null;
            $this->errorHandler->handle($throwable, 'sdk_init');
        }

        return $this->client;
    }

    /**
     * The extension, for what the client does not pass on: versions and flags.
     */
    public function getExtension(): ExtensionInterface
    {
        return $this->extension ?? ($this->extension = new PerfbaseExtension());
    }

    /**
     * @throws \Perfbase\SDK\Exception\PerfbaseInvalidConfigException
     */
    public function createSdkConfig(): Config
    {
        return Config::fromArray([
            'api_key' => ConfigNormalizer::string($this->config['api_key'] ?? null),
            'api_url' => ConfigNormalizer::string($this->config['api_url'] ?? null, 'https://ingress.perfbase.cloud'),
            'flags' => ConfigNormalizer::int($this->config['flags'] ?? null, FeatureFlags::DefaultFlags),
            'timeout' => ConfigNormalizer::int($this->config['timeout'] ?? null, 10),
            'proxy' => ConfigNormalizer::stringOrNull($this->config['proxy'] ?? null),
        ]);
    }
}
