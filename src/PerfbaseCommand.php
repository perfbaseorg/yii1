<?php

declare(strict_types=1);

namespace Perfbase\Yii1;

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\Yii1\Buffer\BufferException;
use Perfbase\Yii1\Buffer\TraceBuffer;
use Perfbase\Yii1\Profiling\AbstractProfiler;
use Perfbase\Yii1\Support\CommandLine;
use Perfbase\Yii1\Support\TraceText;

/**
 * Sends, clears and shows traces. Never profiled itself.
 */
class PerfbaseCommand extends \CConsoleCommand
{
    /**
     * `yiic perfbase sync` sends the buffered traces to Perfbase.
     *
     * @param mixed $dryRun `--dryRun`: show what is waiting and send nothing
     */
    public function actionSync($dryRun = false): int
    {
        try {
            $component = $this->component();
            $buffer = $component->getBuffer();

            if ($buffer === null) {
                $this->out("Traces are sent at once (sending mode \"sync\"), nothing is buffered.\n");
                return 0;
            }

            if ($dryRun) {
                $this->out(sprintf(
                    "%d traces waiting (%d bytes) in %s.\n",
                    $buffer->count(),
                    $buffer->bytes(),
                    $buffer->location()
                ));
                return 0;
            }

            $result = $component->createSender($buffer)->send();
        } catch (BufferException | PerfbaseException $e) {
            return $this->failed($e->getMessage());
        } catch (\Throwable $e) {
            // The class only: a database error can quote a trace.
            return $this->failed(sprintf('sending failed (%s), the traces are kept.', get_class($e)));
        }

        $this->out(sprintf("Sent %d traces.\n", $result['sent']));

        // Already logged by the sender.
        if ($result['error'] !== null) {
            $this->out('Perfbase: ' . $result['error'] . "\n");
            return 1;
        }

        return 0;
    }

    /**
     * `yiic perfbase clear` deletes the buffered traces without sending them.
     *
     * @param mixed $force `--force`: do not ask first
     */
    public function actionClear($force = false): int
    {
        try {
            $buffer = $this->component()->getBuffer();

            if ($buffer === null) {
                $this->out("Traces are sent at once (sending mode \"sync\"), nothing is buffered.\n");
                return 0;
            }

            $waiting = $buffer->count();

            if ($waiting === 0 || (!$force && !$this->confirm("Delete $waiting waiting traces unsent?"))) {
                $this->out("Nothing was deleted.\n");
                return 0;
            }

            $this->out(sprintf("Deleted %d traces.\n", $buffer->clear()));
            $buffer->renewCachedBytes();
        } catch (BufferException $e) {
            return $this->failed($e->getMessage());
        } catch (\Throwable $e) {
            return $this->failed(sprintf('clearing failed (%s).', get_class($e)));
        }

        return 0;
    }

    /**
     * `yiic perfbase show` prints what a trace holds, without sending it.
     *
     * @param mixed $run `--run="..."`: run this command, print its trace and send nothing
     */
    public function actionShow($run = ''): int
    {
        if (!function_exists('perfbase_decode')) {
            return $this->refused('The installed Perfbase extension cannot print traces. Update it, then try again.');
        }

        $status = 0;
        $failure = null;

        try {
            $component = $this->component();

            if (is_string($run) && $run !== '') {
                $args = CommandLine::split($run);
                $runner = \Yii::app() instanceof \CConsoleApplication ? \Yii::app()->getCommandRunner() : null;
                // For a name it does not know, Yii would only print its help.
                if ($runner === null || $args === [] || !isset($runner->commands[strtolower($args[0])])) {
                    return $this->refused(sprintf('Perfbase: there is no command "%s".', $args[0] ?? ''));
                }

                $traces = AbstractProfiler::capture(function () use ($component, $runner, $args, &$status, &$failure): void {
                    try {
                        $status = $component->asOwnRun($runner, $args);
                    } catch (\Throwable $e) {
                        // Its trace is printed first.
                        $failure = $e;
                    }
                });
                if ($traces === [] && $failure === null) {
                    return $this->refused(
                        'Nothing was recorded. See "enabled", "include" and "exclude" of the perfbase component.'
                    );
                }
            } else {
                $buffer = $component->getBuffer();
                if ($buffer === null) {
                    return $this->refused(
                        'Traces are sent at once, so none is waiting. Name a command: yiic perfbase show --run="..."'
                    );
                }
                $newest = $buffer->newest();
                if ($newest === null) {
                    $this->out("No trace is waiting.\n");
                    return 0;
                }
                $traces = [$newest];
            }
        } catch (BufferException $e) {
            return $this->failed($e->getMessage());
        } catch (\Throwable $e) {
            return $this->failed(sprintf('reading failed (%s).', get_class($e)));
        }

        foreach ($traces as $payload) {
            $trace = perfbase_decode($payload);
            if ($trace === false) {
                return $this->refused('The trace is damaged.');
            }
            foreach (TraceText::lines($trace) as $line) {
                $this->out($line . "\n");
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $status;
    }

    public function getHelp(): string
    {
        return "Usage:\n  yiic perfbase sync [--dryRun]\n  yiic perfbase clear [--force]\n  yiic perfbase show [--run=\"...\"]\n";
    }

    protected function out(string $text): void
    {
        echo $text;
    }

    private function refused(string $message): int
    {
        $this->out($message . "\n");

        return 1;
    }

    private function component(): PerfbaseComponent
    {
        $component = PerfbaseComponent::current();
        if ($component === null) {
            throw new BufferException('The perfbase component is not loaded: add it to `preload`.');
        }

        return $component;
    }

    private function failed(string $message): int
    {
        \Yii::log('Perfbase: ' . $message, \CLogger::LEVEL_WARNING, 'perfbase');
        TraceBuffer::flushLog();
        $this->out('Perfbase: ' . $message . "\n");

        return 1;
    }
}
