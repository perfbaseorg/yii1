<?php

declare(strict_types=1);

namespace Perfbase\Yii1;

use Perfbase\SDK\Exception\PerfbaseException;
use Perfbase\Yii1\Buffer\BufferException;
use Perfbase\Yii1\Buffer\TraceBuffer;

/**
 * Sends and clears the buffered traces. Never profiled itself.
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

    public function getHelp(): string
    {
        return "Usage:\n  yiic perfbase sync [--dryRun]\n  yiic perfbase clear [--force]\n";
    }

    protected function out(string $text): void
    {
        echo $text;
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
