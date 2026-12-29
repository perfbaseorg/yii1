<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Fixtures;

use Perfbase\SDK\Http\HttpClientInterface;
use Perfbase\SDK\SubmitResult;

/**
 * Answers each upload with the next queued outcome and keeps the bodies.
 */
class QueuedHttpClient implements HttpClientInterface
{
    /** @var array<int, string> */
    public array $bodies = [];

    /** @var array<int, SubmitResult|\Throwable> */
    private array $outcomes;

    /**
     * @param array<int, SubmitResult|\Throwable> $outcomes
     */
    public function __construct(array $outcomes)
    {
        $this->outcomes = $outcomes;
    }

    public function post(string $endpoint, array $options = []): SubmitResult
    {
        $this->bodies[] = (string) ($options['body'] ?? '');
        $outcome = array_shift($this->outcomes) ?? SubmitResult::success();

        if ($outcome instanceof \Throwable) {
            throw $outcome;
        }

        return $outcome;
    }
}
