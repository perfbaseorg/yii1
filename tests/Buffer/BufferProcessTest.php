<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Tests\Buffer;


require_once __DIR__ . '/BufferTestCase.php';

/**
 * perfbase sync in real processes against a real HTTP server.
 *
 * SQLite and files always; MySQL and PostgreSQL when a server is given.
 */
class BufferProcessTest extends BufferTestCase
{
    private string $backend = '';

    /** @return array<string, array{string}> */
    public static function backends(): array
    {
        return ['sqlite' => ['sqlite'], 'mysql' => ['mysql'], 'pgsql' => ['pgsql'], 'file' => ['file']];
    }

    /** @dataProvider backends */
    public function testBytesArriveAsStored(string $backend): void
    {
        $this->useBackend($backend);
        $payloads = [random_bytes(10), "\0\n\r" . random_bytes(300000), 'PBB1'];
        foreach ($payloads as $payload) {
            $this->buffer()->store($payload, '1.2.3', 7);
        }
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')));

        $requests = $this->requests();
        self::assertCount(1, $requests);
        self::assertSame('PBB1', $requests[0]['magic']);
        self::assertSame('Bearer key-one', $requests[0]['authorization']);
        self::assertSame('application/vnd.perfbase.batch', $requests[0]['type']);
        self::assertSame(array_map('sha1', $payloads), array_column($requests[0]['traces'], 'sha1'));
        $header = $requests[0]['traces'][0]['header'];
        self::assertSame(['id', 'w', 'v', 't'], array_keys($header));
        self::assertSame([7, '1.2.3'], [$header['w'], $header['v']]);
        self::assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider backends */
    public function testTwoRunsAtOnceNeverSendATraceTwice(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedTraces(1500);
        $this->startIngest();
        file_put_contents($this->ingest . '/delay', '100');
        // One server process, so it takes one request at a time; the runs still overlap.
        $gate = $this->directory . '/go';
        $first = $this->startSync('key-one', $gate);
        $second = $this->startSync('key-two', $gate);
        $this->waitFor(function () use ($gate): bool {
            return count(glob($gate . '-*') ?: []) === 2;
        });
        touch($gate);

        self::assertSame(0, $this->finish($first), $this->output('key-one'));
        self::assertSame(0, $this->finish($second), $this->output('key-two'));

        $ids = [];
        $senders = [];
        foreach ($this->requests() as $request) {
            $senders[$request['authorization']] = true;
            foreach ($request['traces'] as $trace) {
                $ids[] = $trace['header']['id'];
            }
        }
        self::assertCount(2, $senders, 'Both runs must have sent something.');
        self::assertCount(1500, $ids);
        self::assertCount(1500, array_unique($ids));
        self::assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider backends */
    public function testARunKilledWhileSendingLosesNothing(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedTraces(150);
        $this->startIngest();
        file_put_contents($this->ingest . '/delay', '20000');

        $victim = $this->startSync('key-one');
        $this->waitFor(function (): bool {
            return $this->requests() !== [];
        });
        proc_terminate($victim, 9);
        $this->finish($victim);

        self::assertSame(150, $this->buffer()->count());

        // A fresh server, as the old one is still waiting.
        proc_terminate($this->processes[0], 9);
        unlink($this->ingest . '/delay');
        $this->startIngest();

        // The claim of the dead run still holds: only the other 50 are free.
        self::assertSame(0, $this->finish($this->startSync('key-two')), $this->output('key-two'));
        self::assertSame(100, $this->buffer()->count());

        if ($backend === 'file') {
            foreach (glob($this->directory . '/runtime/perfbase/*.claim-*') ?: [] as $file) {
                rename($file, (string) preg_replace('/claim-\d+-/', 'claim-' . (time() - 1) . '-', $file));
            }
        } else {
            $this->db()->createCommand('UPDATE perfbase_traces SET claimed_until = ' . (time() - 1))->execute();
        }

        self::assertSame(0, $this->finish($this->startSync('key-three')));
        self::assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider backends */
    public function testIngestThatIsAwayKeepsEverything(string $backend): void
    {
        $this->useBackend($backend);
        $this->buffer()->store('trace', '1.0.0', 1);
        $this->port = $this->freePort();

        self::assertSame(1, $this->finish($this->startSync('key-one')));

        self::assertSame(['trace'], array_column($this->waiting(), 'payload'));
        self::assertStringContainsString('log: Perfbase: no answer from the ingest', $this->output('key-one'));
    }

    /**
     * A process of its own, so that only sending is measured.
     *
     * @dataProvider backends
     */
    public function testSendingAFullRequestHoldsEachPayloadOnce(string $backend): void
    {
        $this->useBackend($backend);
        $this->seedTraces(100, function (): string {
            return random_bytes(160 * 1024);
        });
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->output('key-one'));

        self::assertCount(100, $this->requests()[0]['traces']);
        if (!preg_match('/peak=(\d+)/', $this->output('key-one'), $match)) {
            self::fail($this->output('key-one'));
        }
        if (getenv('PERFBASE_TEST_SHOW_PEAK')) {
            fwrite(STDERR, sprintf("\n%s: peak %.1f MB\n", $backend, $match[1] / 1048576));
        }
        // 16 MB of payloads, held once: the body goes to disk as it is built.
        self::assertLessThan(36 * 1048576, (int) $match[1]);
    }

    /**
     * The ingest limits the whole body, not the payloads in it.
     *
     * @dataProvider backends
     */
    public function testTheFramingCountsTowardsTheSizeOfARequest(string $backend): void
    {
        ini_set('memory_limit', '512M');
        $this->useBackend($backend);
        // 96 bytes under 16 MB together, so only the framing takes them over.
        $payloads = [];
        for ($i = 0; $i < 16; $i++) {
            $payloads[] = random_bytes(1048570);
            $this->buffer()->store($payloads[$i], '1.0.0', 1);
        }
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->output('key-one'));

        $requests = $this->requests();
        self::assertCount(2, $requests);
        $sent = [];
        foreach ($requests as $request) {
            $sent = array_merge($sent, array_column($request['traces'], 'sha1'));
        }
        self::assertEqualsCanonicalizing(array_map('sha1', $payloads), $sent);
        self::assertSame(0, $this->buffer()->count());
    }

    /** @dataProvider backends */
    public function testATraceTooLargeForAnyRequestDoesNotBlockTheOthers(string $backend): void
    {
        ini_set('memory_limit', '512M');
        $this->useBackend($backend);
        // Fits the limit alone, not with the framing around it.
        $this->buffer()->store(str_repeat('x', 16 * 1048576 - 50), '1.0.0', 1);
        usleep(1100000); // Created at is in whole seconds.
        $this->buffer()->store('second', '1.0.0', 1);
        $this->buffer()->store('third', '1.0.0', 1);
        $this->startIngest();

        self::assertSame(0, $this->finish($this->startSync('key-one')), $this->output('key-one'));

        $requests = $this->requests();
        self::assertCount(1, $requests);
        self::assertEqualsCanonicalizing([sha1('second'), sha1('third')], array_column($requests[0]['traces'], 'sha1'));
        self::assertSame(0, $this->buffer()->count());
        self::assertMatchesRegularExpression(
            '/log: Perfbase: the ingest refused trace [0-9a-f-]{36} \(413\), it is deleted\./',
            $this->output('key-one')
        );
    }

    /**
     * The migration through `yiic migrate`, as the README says.
     *
     * @dataProvider backends
     */
    public function testYiicMigrateMakesTheTableAndTakesItBack(string $backend): void
    {
        if ($backend === 'file') {
            $this->expectNotToPerformAssertions();
            return;
        }

        if ($backend === 'pgsql' && version_compare(\Yii::getVersion(), '1.1.22', '<')) {
            self::markTestSkipped('Before 1.1.22, Yii itself cannot read a table of PostgreSQL 12 or newer.');
        }

        $this->useBackend($backend);
        $db = $this->db();
        $db->createCommand('DROP TABLE IF EXISTS perfbase_traces')->execute();
        $db->createCommand('DROP TABLE IF EXISTS perfbase_migration')->execute();

        $run = function (array $action): int {
            return $this->finish($this->start(
                array_merge(
                    [PHP_BINARY, __DIR__ . '/../Fixtures/worker.php', 'migrate'],
                    $action,
                    ['--migrationPath=perfbase.migrations', '--migrationTable=perfbase_migration', '--interactive=0']
                ),
                ['PERFBASE_WORKER' => $this->workerSettings('migrate')],
                'migrate'
            ));
        };

        self::assertSame(0, $run([]), $this->output('migrate'));
        $db->getSchema()->refresh();
        self::assertNotNull($db->getSchema()->getTable('perfbase_traces', true), $this->output('migrate'));
        $this->buffer()->store(random_bytes(200000), '1.0.0', 1);
        self::assertSame(200000, strlen($this->waiting()[0]['payload']));

        self::assertSame(0, $run(['down', '1']), $this->output('migrate'));
        $db->getSchema()->refresh();
        self::assertNull($db->getSchema()->getTable('perfbase_traces', true), $this->output('migrate'));
        $db->createCommand('DROP TABLE perfbase_migration')->execute();
    }

    /** `clear` without a terminal to answer at deletes nothing. */
    public function testClearWithNobodyToAskDeletesNothing(): void
    {
        $this->useBackend('file');
        $this->buffer()->store('trace', '1.0.0', 1);
        $run = function (array $options): int {
            return $this->finish($this->start(
                array_merge([PHP_BINARY, __DIR__ . '/../Fixtures/worker.php', 'perfbase', 'clear'], $options),
                ['PERFBASE_WORKER' => $this->workerSettings('clear')],
                'clear'
            ));
        };

        self::assertSame(0, $run([]), $this->output('clear'));
        self::assertSame(1, $this->buffer()->count());
        self::assertSame(0, $run(['--force']), $this->output('clear'));
        self::assertSame(0, $this->buffer()->count());
    }

    public function testAFailedInsertLeavesTheTransactionOfTheAppUsable(): void
    {
        $tried = 0;
        foreach (['sqlite', 'mysql', 'pgsql'] as $backend) {
            if ($this->connection($backend) === null) {
                continue;
            }
            $this->useBackend($backend);
            $db = $this->db();
            $db->createCommand('DROP TABLE perfbase_traces')->execute();

            $transaction = $db->beginTransaction();
            $this->buffer()->store('trace', '1.0.0', 1);
            self::assertSame(1, (int) $db->createCommand('SELECT 1')->queryScalar());
            $transaction->commit();
            $tried++;
        }
        self::assertGreaterThan(0, $tried);
        self::assertNotEmpty($this->logs());
    }

    /** @dataProvider backends */
    public function testATraceSavedInsideATransactionIsThereAfterTheCommit(string $backend): void
    {
        $this->useBackend($backend);
        if ($backend === 'file') {
            $this->command('call');
        } else {
            $transaction = $this->db()->beginTransaction();
            $this->command('call');
            $transaction->commit();
        }

        self::assertCount(1, $this->waiting());
    }

    /** One transaction, as a commit for each row is slow on a busy machine. */
    private function seedTraces(int $count, ?callable $payload = null): void
    {
        $seed = function () use ($count, $payload): void {
            for ($i = 0; $i < $count; $i++) {
                $this->buffer()->store($payload === null ? "trace-$i" : $payload(), '1.0.0', 1);
            }
        };
        if ($this->backend === 'file') {
            $seed();
        } else {
            $transaction = $this->db()->beginTransaction();
            $seed();
            $transaction->commit();
        }
        self::assertSame($count, $this->buffer()->count());
    }

    /** @return array<string, mixed>|null */
    private function connection(string $backend): ?array
    {
        if ($backend === 'sqlite') {
            return ['class' => 'CDbConnection', 'connectionString' => 'sqlite:' . $this->directory . '/buffer.sqlite'];
        }

        $host = getenv('PERFBASE_TEST_' . strtoupper($backend) . '_HOST');

        return $host ? [
            'class' => 'CDbConnection',
            'connectionString' => "$backend:host=$host;dbname=perfbase",
            'username' => 'perfbase',
            'password' => 'perfbase',
        ] + ($backend === 'mysql' ? ['charset' => 'utf8mb4'] : []) : null;
    }

    private function useBackend(string $backend): void
    {
        $this->backend = $backend;
        if ($backend === 'file') {
            $this->bootMode('file');
            return;
        }

        $connection = $this->connection($backend);
        if ($connection === null) {
            self::markTestSkipped("No $backend server given.");
        }

        $this->boot(['mode' => 'database'], [], ['db' => $connection]);
        $this->createTable();
    }

    private function workerSettings(string $apiKey): string
    {
        return (string) json_encode([
            'name' => $apiKey,
            'directory' => $this->directory,
            'db' => $this->connection($this->backend === 'file' ? 'sqlite' : $this->backend),
            'api_key' => $apiKey,
            'url' => "http://127.0.0.1:$this->port",
            'sending' => ['mode' => $this->backend === 'file' ? 'file' : 'database'],
        ]);
    }

    /** @return resource */
    private function startSync(string $apiKey, string $gate = '')
    {
        return $this->processes[] = $this->start(
            [PHP_BINARY, '-d', 'memory_limit=' . (getenv('PERFBASE_TEST_WORKER_MEMORY') ?: '128M'), __DIR__ . '/../Fixtures/worker.php', 'perfbase', 'sync'],
            ['PERFBASE_WORKER' => $this->workerSettings($apiKey), 'PERFBASE_WORKER_GATE' => $gate],
            $apiKey
        );
    }

    private function output(string $name): string
    {
        return (string) @file_get_contents($this->directory . "/$name.log");
    }
}
