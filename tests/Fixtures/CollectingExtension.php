<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Fixtures;

use Perfbase\SDK\Extension\ExtensionInterface;

/**
 * Collects calls and attributes until reset(), as the native extension does.
 */
class CollectingExtension implements ExtensionInterface
{
    /** @var array<int, string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $attributes = [];

    public ?string $failingAttribute = null;

    public function call(string $function): void
    {
        $this->calls[] = $function;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function startSpan(string $spanName, int $flags, array $attributes = []): void
    {
    }

    public function stopSpan(string $spanName): void
    {
    }

    public function getSpanData(string $spanName = ''): string
    {
        return (string) json_encode(['calls' => $this->calls, 'attributes' => $this->attributes]);
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getWireVersion(): int
    {
        return 1;
    }

    public function getFlags(): int
    {
        return 0;
    }

    public function setAttribute(string $key, string $value): void
    {
        if ($key === $this->failingAttribute) {
            throw new \RuntimeException('attribute rejected');
        }

        $this->attributes[$key] = $value;
    }

    public function reset(): void
    {
        $this->calls = [];
        $this->attributes = [];
    }
}
