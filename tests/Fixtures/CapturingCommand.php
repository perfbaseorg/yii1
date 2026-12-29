<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Fixtures;

use Perfbase\Yii1\PerfbaseCommand;

/**
 * Keeps what the command writes and answers its question.
 */
class CapturingCommand extends PerfbaseCommand
{
    public string $output = '';
    public bool $confirmAnswer = false;

    protected function out(string $text): void
    {
        $this->output .= $text;
    }

    public function confirm($message, $default = false)
    {
        $this->output .= $message;

        return $this->confirmAnswer;
    }
}
