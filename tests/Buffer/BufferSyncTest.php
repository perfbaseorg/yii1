<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Buffer;

use Perfbase\Yii1\Tests\Fixtures\CapturingCommand;

require_once __DIR__ . '/BufferTestCase.php';

/**
 * perfbase sync and perfbase clear against a real HTTP server.
 */
class BufferSyncTest extends BufferTestCase
{
    private const OLD = '0b0e7c1a-5d2f-4a6b-9c3d-1e2f3a4b5c6d.tmp';
    private const RECENT = '7f1d2c3b-4a5e-4f60-8b9a-0c1d2e3f4a5b.tmp';

    private string $output = '';

    /** @dataProvider stores */
    public function testSendsOldestFirstInRequestsOfAHundred(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(250);

        self::assertSame(0, $this->sync());

        $requests = $this->requests();
        self::assertSame([100, 100, 50], array_map(function (array $r): int {
            return count($r['traces']);
        }, $requests));
        self::assertSame(sha1('trace-0'), $requests[0]['traces'][0]['sha1']);
        self::assertSame(sha1('trace-249'), $requests[2]['traces'][49]['sha1']);
        self::assertSame(['id', 'w', 'v', 't'], array_keys($requests[0]['traces'][0]['header']));
        self::assertSame(['PBB1', 'POST', '/v1/submit', 'Bearer test-key', 'application/vnd.perfbase.batch'], [
            $requests[0]['magic'], $requests[0]['method'], $requests[0]['path'],
            $requests[0]['authorization'], $requests[0]['type'],
        ]);
        self::assertSame(0, $this->buffer()->count());
        self::assertStringContainsString('Sent 250 traces.', $this->output);
    }

    /** @dataProvider stores */
    public function testNothingWaitingAndDryRun(string $mode): void
    {
        $this->prepare($mode);

        self::assertSame(0, $this->sync());
        $this->seedTraces(2);
        self::assertSame(0, $this->run_('sync', ['dryRun' => true]));

        self::assertStringContainsString('2 traces waiting (', $this->output);
        self::assertStringContainsString($mode === 'file' ? '/runtime/perfbase.' : 'in perfbase_traces.', $this->output);
        self::assertSame(2, $this->buffer()->count());
        self::assertSame([], $this->requests());
    }

    /** @dataProvider stores */
    public function testEachTraceIsKeptOrDeletedByItsAnswer(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(8);
        // In order of the traces; null means the answer does not name it.
        $this->answer(['per' => [202, 400, 413, 415, 422, 429, 503, null]]);

        self::assertSame(0, $this->sync());

        self::assertSame(['trace-5', 'trace-6', 'trace-7'], array_column($this->waiting(), 'payload'));
        self::assertCount(4, $this->logs());
        self::assertStringNotContainsString('trace-1', implode('', $this->logs()));
    }

    /** @return array<string, array{string, int}> */
    public static function outages(): array
    {
        $cases = [];
        foreach (['database', 'file'] as $mode) {
            foreach (['no answer' => 0, 'server error' => 500, 'month full' => 429, 'key refused' => 401, 'forbidden' => 403, 'redirect' => 302] as $name => $status) {
                $cases["$mode, $name"] = [$mode, $status];
            }
        }

        return $cases;
    }

    /** @dataProvider outages */
    public function testRequestThatFailsKeepsEverythingAndStops(string $mode, int $status): void
    {
        $this->prepare($mode, $status !== 0);
        $this->seedTraces(150);
        if ($status !== 0) {
            $this->answer(['status' => $status]);
        }

        self::assertSame(1, $this->sync());

        self::assertCount($status === 0 ? 0 : 1, $status === 0 ? [] : $this->requests());
        self::assertCount(150, $this->waiting());
        self::assertCount(1, $this->logs());
        self::assertStringContainsString(
            $status === 0 ? 'no answer from the ingest' : "answered $status",
            $this->logs()[0]
        );
    }

    public function testAnswerThatTakesNoTraceStopsTheRun(): void
    {
        $this->prepare('database');
        $this->seedTraces(150);
        $this->answer(['all' => 429]);

        self::assertSame(1, $this->sync());
        self::assertCount(1, $this->requests());
        self::assertCount(150, $this->waiting());
    }

    public function testAnswerWithoutResultsKeepsEverything(): void
    {
        $this->prepare('database');
        $this->seedTraces(2);
        $this->answer(['status' => 200, 'body' => '<html>hello</html>']);

        self::assertSame(1, $this->sync());
        self::assertCount(2, $this->waiting());
    }

    /** @dataProvider stores */
    public function testASingleTraceRefusedAsTooLargeIsDeleted(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(1);
        $this->answer(['status' => 413]);

        self::assertSame(0, $this->sync());

        self::assertSame(0, $this->buffer()->count());
        self::assertStringContainsString('(413), it is deleted', $this->logs()[0]);
    }

    public function testSeveralTracesRefusedAsTooLargeAreKept(): void
    {
        $this->prepare('file');
        $this->seedTraces(2);
        $this->answer(['status' => 413]);

        self::assertSame(1, $this->sync());
        self::assertSame(2, $this->buffer()->count());
    }

    public function testTheSetTimeoutIsForConnectingOnly(): void
    {
        $this->prepare('file');
        $this->component()->timeout = 1;
        $this->seedTraces(1);
        file_put_contents($this->ingest . '/delay', '2000');

        self::assertSame(0, $this->sync());
        self::assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider stores */
    public function testOldTracesAreDeletedUnsent(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(3);
        $this->component()->sending = ['mode' => $mode, 'max_age_hours' => 1];

        if ($mode === 'database') {
            $this->db()->createCommand('UPDATE perfbase_traces SET created_at = :then WHERE id <= 2')
                ->execute([':then' => gmdate('Y-m-d\TH:i:s\Z', time() - 7200)]);
        } else {
            foreach (array_slice($this->files(), 0, 2) as $file) {
                rename($file, dirname($file) . '/' . (time() - 7200) . '000000' . substr(basename($file), 16));
            }
        }

        self::assertSame(0, $this->sync());

        self::assertSame([sha1('trace-2')], array_column($this->requests()[0]['traces'], 'sha1'));
        self::assertStringContainsString('deleted 2 traces', $this->logs()[0]);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testDamagedRowsAreRemovedAndTheOthersSent(): void
    {
        $this->prepare('database');
        $this->seedTraces(4);
        foreach (["payload = '!!!' WHERE id = 1", 'size = 999 WHERE id = 2', 'wire_version = 0 WHERE id = 3'] as $damage) {
            $this->db()->createCommand("UPDATE perfbase_traces SET $damage")->execute();
        }

        self::assertSame(0, $this->sync());

        self::assertSame([sha1('trace-3')], array_column($this->requests()[0]['traces'], 'sha1'));
        self::assertStringContainsString('removed 3 damaged', $this->logs()[0]);
        self::assertSame(0, $this->buffer()->count());
    }

    public function testDamagedFilesAreRemovedAndTheOthersSent(): void
    {
        $this->prepare('file');
        $this->seedTraces(4);
        $files = $this->files();
        file_put_contents($files[0], '');
        file_put_contents($files[1], "not json\nabc");
        file_put_contents($files[2], substr((string) file_get_contents($files[2]), 0, -2));

        self::assertSame(0, $this->sync());

        self::assertSame([sha1('trace-3')], array_column($this->requests()[0]['traces'], 'sha1'));
        self::assertStringContainsString('removed 3 damaged', $this->logs()[0]);
        self::assertSame([], $this->files());
    }

    /** @dataProvider stores */
    public function testATraceWithAHeaderTheIngestCannotReadIsDropped(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(2);
        if ($mode === 'file') {
            $this->buffer()->store('long', str_repeat('9', 2000), 1);
        } else {
            // The columns of MySQL and PostgreSQL refuse these; SQLite takes anything.
            foreach ([str_repeat('9', 2000), "1.0\xff"] as $version) {
                $this->buffer()->store($version, '1.0.0', 1);
                $this->db()->createCommand('UPDATE perfbase_traces SET extension_version = :version WHERE payload = :payload')
                    ->execute([':version' => $version, ':payload' => base64_encode($version)]);
            }
        }

        self::assertSame(0, $this->sync());

        self::assertSame([sha1('trace-0'), sha1('trace-1')], array_column($this->requests()[0]['traces'], 'sha1'));
        self::assertSame(0, $this->buffer()->count());
        self::assertStringContainsString($mode === 'file' ? 'removed 1 damaged' : 'removed 2 damaged', $this->logs()[0]);
    }

    public function testHalfWrittenFilesAreIgnoredAndRemovedLater(): void
    {
        $this->prepare('file');
        $this->seedTraces(1);
        $directory = $this->directory . '/runtime/perfbase';
        file_put_contents($directory . '/' . self::OLD, 'half');
        touch($directory . '/' . self::OLD, time() - 7200);
        // Not named as this package names them: somebody else's files.
        $foreign = ['other.tmp', 'upload-' . self::OLD, self::OLD . '.tmp'];
        foreach ($foreign as $name) {
            file_put_contents($directory . '/' . $name, 'theirs');
            touch($directory . '/' . $name, time() - 7200);
        }
        file_put_contents($directory . '/' . self::RECENT, 'half');

        self::assertSame(0, $this->sync());

        self::assertCount(1, $this->requests()[0]['traces']);
        self::assertFileDoesNotExist($directory . '/' . self::OLD);
        self::assertFileExists($directory . '/' . self::RECENT);

        $this->buffer()->clear();
        foreach ($foreign as $name) {
            self::assertFileExists($directory . '/' . $name);
        }
    }

    /** @dataProvider stores */
    public function testClaimOfADeadRunRunsOut(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(2);
        $this->buffer()->claim('dead');

        self::assertSame(0, $this->sync());
        self::assertSame([], $this->requests());

        if ($mode === 'database') {
            $until = (int) $this->db()->createCommand('SELECT claimed_until FROM perfbase_traces')->queryScalar();
            self::assertEqualsWithDelta(time() + 120, $until, 5);
            $this->db()->createCommand('UPDATE perfbase_traces SET claimed_until = ' . (time() - 1))->execute();
        } else {
            foreach ($this->files() as $file) {
                rename($file, (string) preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }
        }

        self::assertSame(0, $this->sync());
        self::assertCount(2, $this->requests()[0]['traces']);
        self::assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider stores */
    public function testClearAsksUnlessForced(string $mode): void
    {
        $this->prepare($mode);
        $this->seedTraces(3);

        self::assertSame(0, $this->run_('clear', [], false));
        self::assertSame(3, $this->buffer()->count());
        self::assertStringContainsString('Delete 3 waiting traces unsent?', $this->output);

        self::assertSame(0, $this->run_('clear', [], true));
        self::assertSame(0, $this->buffer()->count());

        $this->seedTraces(2);
        self::assertSame(0, $this->run_('clear', ['force' => true]));
        self::assertSame(0, $this->buffer()->count());
        self::assertStringContainsString('Deleted 2 traces.', $this->output);
    }

    public function testCommandsHaveNothingToDoInSyncMode(): void
    {
        $this->boot(['mode' => 'sync']);

        self::assertSame(0, $this->sync());
        self::assertSame(0, $this->run_('clear', ['force' => true]));
        self::assertStringContainsString('nothing is buffered', $this->output);
    }

    public function testMissingApiKeyIsSaidAndNothingIsLost(): void
    {
        $this->boot(['mode' => 'file'], ['class' => \Perfbase\Yii1\PerfbaseComponent::class, 'api_key' => '']);
        $this->buffer()->store('trace', '1.0.0', 1);

        self::assertSame(1, $this->sync());
        self::assertStringContainsString('API key is required', $this->output);
        self::assertSame(1, $this->buffer()->count());
    }

    public function testTheRealSenderIsBuiltFromTheSettings(): void
    {
        // Nothing listens on this port.
        $this->boot(['mode' => 'file'], [
            'class' => \Perfbase\Yii1\PerfbaseComponent::class,
            'api_url' => 'https://127.0.0.1:' . $this->freePort(),
        ]);
        $this->buffer()->store('trace', '1.0.0', 1);

        self::assertSame(1, $this->sync());
        self::assertStringContainsString('no answer from the ingest', $this->output);
        self::assertSame(1, $this->buffer()->count());
    }

    public function testADatabaseThatFailsIsReportedByItsClassOnly(): void
    {
        $this->boot(['mode' => 'database']); // no table

        self::assertSame(1, $this->sync());
        self::assertStringContainsString('sending failed (CDbException), the traces are kept.', $this->output);
        self::assertStringNotContainsString('SELECT', $this->output . implode('', $this->logs()));
    }

    public function testAFolderThatCannotBeReadIsNamed(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root reads every folder.');
        }

        $this->prepare('file');
        $this->seedTraces(1);
        chmod($this->directory . '/runtime/perfbase', 0000);

        self::assertSame(1, $this->sync());
        self::assertStringContainsString('Run perfbase sync as the user of your app', $this->output);
    }

    private function prepare(string $mode, bool $ingest = true): void
    {
        if ($ingest) {
            $this->startIngest();
        } else {
            $this->port = $this->freePort();
        }
        $this->bootMode($mode);
    }

    private function seedTraces(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->buffer()->store("trace-$i", '1.0.0', 1);
        }
        self::assertSame($count, $this->buffer()->count());
    }

    private function sync(): int
    {
        return $this->run_('sync');
    }

    /** @param array<string, bool> $options */
    private function run_(string $action, array $options = [], bool $confirm = false): int
    {
        $command = new CapturingCommand('perfbase', new \CConsoleCommandRunner());
        $command->confirmAnswer = $confirm;

        // As `yiic perfbase <action> --option` would parse it.
        $code = $command->run(array_merge([$action], array_map(function (string $name): string {
            return "--$name";
        }, array_keys($options))));
        $this->output .= $command->output;

        return (int) $code;
    }
}
