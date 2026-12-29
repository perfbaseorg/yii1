<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Buffer;

/**
 * One row per trace. Every step is a single statement: no transaction and no
 * lock is held while a trace is sent.
 */
class DatabaseBuffer extends TraceBuffer
{
    public const TABLE = '{{perfbase_traces}}';

    /** How much payload is fetched at once: MySQL holds a whole result in memory. */
    private const FETCH_BYTES = 2097152;

    private const SAVEPOINT = 'perfbase_trace';

    /** The condition for a row that no run holds. */
    private const FREE = '(claim IS NULL OR claimed_until <= :now)';

    public function location(): string
    {
        return $this->tableName();
    }

    public function db(): \CDbConnection
    {
        $id = $this->settings['connection'] ?? 'db';
        $db = $id instanceof \CDbConnection ? $id : \Yii::app()->getComponent(is_string($id) ? $id : 'db');

        if (!$db instanceof \CDbConnection) {
            throw new BufferException('The database connection of perfbase is not a CDbConnection component');
        }

        return $db;
    }

    /** The configured table, with the connection's table prefix in place of `{{` `}}`. */
    public function tableName(): string
    {
        $table = $this->settings['table'] ?? '';
        $table = is_string($table) && $table !== '' ? $table : self::TABLE;

        return (string) preg_replace('/\{\{(.*?)\}\}/', $this->db()->tablePrefix . '$1', $table);
    }

    protected function isolated(\Closure $store): void
    {
        $db = $this->db();

        // Parameter logging would put a copy of the trace into the log.
        $logging = $db->enableParamLogging;
        $db->enableParamLogging = false;

        try {
            if ($db->getCurrentTransaction() === null) {
                $store();
                return;
            }

            // A savepoint: on PostgreSQL a failed statement would otherwise spoil the app's transaction.
            $db->createCommand('SAVEPOINT ' . self::SAVEPOINT)->execute();
            try {
                $store();
            } catch (\Throwable $e) {
                $db->createCommand('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT)->execute();
                throw $e;
            }
            $db->createCommand('RELEASE SAVEPOINT ' . self::SAVEPOINT)->execute();
        } finally {
            $db->enableParamLogging = $logging;
        }
    }

    protected function write(array $header, string $payload): void
    {
        $this->execute(
            'INSERT INTO ' . $this->table()
            . ' (uuid, payload, extension_version, wire_version, created_at, size)'
            . ' VALUES (:uuid, :payload, :extension_version, :wire_version, :created_at, :size)',
            [
                ':uuid' => $header['id'],
                // Text, because a MySQL BLOB holds only 64 kB and PostgreSQL returns streams.
                ':payload' => base64_encode($payload),
                ':extension_version' => $header['v'],
                ':wire_version' => $header['w'],
                ':created_at' => $header['t'],
                ':size' => strlen($payload),
            ]
        );
    }

    public function count(): int
    {
        return (int) $this->db()->createCommand('SELECT COUNT(*) FROM ' . $this->table())->queryScalar();
    }

    public function bytes(): int
    {
        return (int) $this->db()->createCommand('SELECT SUM(size) FROM ' . $this->table())->queryScalar();
    }

    public function newest(): ?string
    {
        $rows = $this->query('SELECT payload FROM ' . $this->table() . ' ORDER BY created_at DESC, id DESC LIMIT 1', []);
        $payload = $rows === [] ? false : base64_decode((string) $rows[0]['payload'], true);

        return $payload === false ? null : $payload;
    }

    public function claim(string $token): ?array
    {
        $now = time();
        $candidates = $this->query(
            'SELECT id, size FROM ' . $this->table() . ' WHERE ' . self::FREE
            . ' ORDER BY created_at, id LIMIT ' . self::BATCH_TRACES,
            [':now' => $now]
        );

        if ($candidates === []) {
            return null;
        }

        $ids = [];
        $bytes = self::BODY_BYTES;
        $groups = [];
        $group = 0;
        $groupBytes = 0;
        foreach ($candidates as $row) {
            $size = (int) $row['size'];
            $bytes += self::bytesInRequest($size);
            if ($ids !== [] && $bytes > self::BATCH_BYTES) {
                break;
            }

            if ($groupBytes > 0 && $groupBytes + $size > self::FETCH_BYTES) {
                $group++;
                $groupBytes = 0;
            }
            $groupBytes += $size;
            $ids[] = $groups[$group][] = (int) $row['id'];
        }

        // The condition is checked again on each row, so another run cannot claim it too.
        $this->execute(
            'UPDATE ' . $this->table() . ' SET claim = :token, claimed_until = :until'
            . ' WHERE id IN (' . implode(',', $ids) . ') AND ' . self::FREE,
            [':token' => $token, ':until' => $now + self::CLAIM_SECONDS, ':now' => $now]
        );

        $traces = [];
        $damaged = [];
        foreach ($groups as $group) {
            $rows = $this->query(
                'SELECT * FROM ' . $this->table() . ' WHERE id IN (' . implode(',', $group) . ')'
                . ' AND claim = :token ORDER BY created_at, id',
                [':token' => $token]
            );

            // Each row is dropped once decoded, so no payload is held as text and bytes.
            while (($row = array_shift($rows)) !== null) {
                $payload = base64_decode((string) $row['payload'], true);

                $trace = [
                    'key' => (int) $row['id'],
                    'id' => (string) $row['uuid'],
                    'w' => (int) $row['wire_version'],
                    'v' => (string) $row['extension_version'],
                    't' => (string) $row['created_at'],
                    'payload' => $payload,
                ];

                if (
                    $payload === false
                    || $payload === ''
                    || strlen($payload) !== (int) $row['size']
                    || $trace['id'] === ''
                    || $trace['v'] === ''
                    || $trace['w'] <= 0
                    || self::header($trace) === null
                ) {
                    $damaged[] = (int) $row['id'];
                    continue;
                }

                $traces[] = $trace;
            }
        }

        $this->delete($damaged);

        return ['traces' => $traces, 'damaged' => count($damaged)];
    }

    public function release(string $token): void
    {
        $this->execute(
            'UPDATE ' . $this->table() . ' SET claim = NULL, claimed_until = NULL WHERE claim = :token',
            [':token' => $token]
        );
    }

    public function delete(array $keys): void
    {
        if ($keys !== []) {
            $this->execute('DELETE FROM ' . $this->table() . ' WHERE id IN (' . implode(',', array_map('intval', $keys)) . ')');
        }
    }

    public function expire(int $before): int
    {
        return $this->execute(
            'DELETE FROM ' . $this->table() . ' WHERE created_at < :before AND ' . self::FREE,
            [':before' => gmdate('Y-m-d\TH:i:s\Z', $before), ':now' => time()]
        );
    }

    public function clear(): int
    {
        return $this->execute('DELETE FROM ' . $this->table());
    }

    private function table(): string
    {
        return $this->db()->quoteTableName($this->tableName());
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private function execute(string $sql, array $parameters = []): int
    {
        return (int) $this->db()->createCommand($sql)->execute($parameters);
    }

    /**
     * @param array<string, int|string> $parameters
     * @return array<int, array<string, mixed>>
     */
    private function query(string $sql, array $parameters): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db()->createCommand($sql)->queryAll(true, $parameters);

        return $rows;
    }
}
