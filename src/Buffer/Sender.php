<?php

declare(strict_types=1);

namespace Perfbase\Yii1\Buffer;

use Perfbase\SDK\Perfbase;

/**
 * Sends the waiting traces in bulk, oldest first.
 */
class Sender
{
    private const RUN_SECONDS = 50;

    /** A request holds up to 16 MB. With the run above it stays within the claim. */
    private const UPLOAD_SECONDS = 60;

    /** The ingest will never take such a trace, so it is not kept. */
    private const REFUSED = [400, 413, 415, 422];

    private TraceBuffer $buffer;
    private string $apiUrl;
    private string $apiKey;
    private int $connectTimeout;
    private ?string $proxy;

    public function __construct(
        TraceBuffer $buffer,
        string $apiUrl,
        string $apiKey,
        int $connectTimeout,
        ?string $proxy = null
    ) {
        $this->buffer = $buffer;
        $this->apiUrl = $apiUrl;
        $this->apiKey = $apiKey;
        $this->connectTimeout = $connectTimeout;
        $this->proxy = $proxy;
    }

    /**
     * @return array{sent: int, error: string|null}
     */
    public function send(): array
    {
        $started = time();
        $token = bin2hex(random_bytes(16));
        $sent = 0;
        $error = null;

        $expired = $this->buffer->expire(time() - $this->buffer->maxAgeSeconds());
        if ($expired > 0) {
            $this->buffer->log(sprintf('deleted %d traces that were too old to send.', $expired));
        }

        try {
            while (time() - $started < self::RUN_SECONDS && ($batch = $this->buffer->claim($token)) !== null) {
                if ($batch['damaged'] > 0) {
                    $this->buffer->log(sprintf('removed %d damaged traces.', $batch['damaged']));
                }

                // Move, do not copy: sendBatch() frees each payload as it goes.
                $traces = $batch['traces'];
                unset($batch);

                if ($traces === []) {
                    continue;
                }

                [$accepted, $error] = $this->sendBatch($traces);
                $sent += $accepted;
                if ($error !== null) {
                    $this->buffer->log($error);
                    break;
                }
            }
        } finally {
            // What was not accepted waits for the next run.
            $this->buffer->release($token);
            $this->buffer->renewCachedBytes();
        }

        return ['sent' => $sent, 'error' => $error];
    }

    /**
     * @param array<int, array<string, mixed>> $traces
     * @return array{int, string|null} Accepted traces, and why the run has to stop
     */
    private function sendBatch(array &$traces): array
    {
        [$status, $answer] = $this->post($traces);

        if ($status === 0) {
            return [0, 'no answer from the ingest, the traces are kept.'];
        }

        $decoded = $status === 200 ? json_decode($answer, true) : null;
        $results = is_array($decoded) && is_array($decoded['results'] ?? null) ? $decoded['results'] : null;

        // A trace too large even on its own can never be sent, and would block the rest.
        if ($status === 413 && count($traces) === 1) {
            $results = [['id' => array_values($traces)[0]['id'], 'status' => 413]];
        }

        if ($results === null) {
            return [0, sprintf('the ingest answered %d, the traces are kept.', $status)];
        }

        $statuses = array_column($results, 'status', 'id');
        $accepted = [];
        $refused = [];

        foreach ($traces as $trace) {
            $code = $statuses[$trace['id']] ?? null;

            if ($code === 202) {
                $accepted[] = $trace['key'];
            } elseif (in_array($code, self::REFUSED, true)) {
                $refused[] = $trace['key'];
                $this->buffer->log(sprintf('the ingest refused trace %s (%d), it is deleted.', $trace['id'], $code));
            }
        }

        $this->buffer->delete(array_merge($accepted, $refused));

        // Nothing got through: more requests would only get the same answer.
        if ($accepted === [] && $refused === []) {
            return [0, 'the ingest took no trace, they are kept.'];
        }

        return [count($accepted), null];
    }

    /**
     * @param array<int, array<string, mixed>> $traces
     * @return array{int, string} Status (0 without an answer) and answer
     */
    private function post(array &$traces): array
    {
        [$body, $length] = $this->body($traces);

        $curl = curl_init(rtrim($this->apiUrl, '/') . '/v1/submit');
        if ($curl === false) {
            throw new BufferException('Cannot start cURL');
        }

        $options = [
            // An upload from a stream, as a POST: the body is not read into memory.
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_INFILE => $body,
            CURLOPT_INFILESIZE => $length,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiKey,
                'Content-Type: application/vnd.perfbase.batch',
                'Accept: application/json',
                'User-Agent: Perfbase-PHP-SDK/' . Perfbase::version(),
                'Expect:',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            // The configured timeout is made for one trace: here it bounds the connecting only.
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => self::UPLOAD_SECONDS,
        ];
        if ($this->proxy !== null) {
            $options[CURLOPT_PROXY] = $this->proxy;
        }

        try {
            curl_setopt_array($curl, $options);
            $answer = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        } finally {
            if (PHP_VERSION_ID < 80000) {
                curl_close($curl);
            }
            unset($curl);
            fclose($body);
        }

        return is_string($answer) ? [$status, $answer] : [0, ''];
    }

    /**
     * The request body, in a stream that goes to disk beyond 2 MB. Each payload
     * is let go once written, so it is never held twice.
     *
     * @param array<int, array<string, mixed>> $traces
     * @return array{resource, int}
     */
    private function body(array &$traces): array
    {
        $body = fopen('php://temp', 'w+b');
        if ($body === false) {
            throw new BufferException('No room to build the request');
        }

        $length = 0;
        $write = function (string $bytes) use ($body, &$length): void {
            if (@fwrite($body, $bytes) !== strlen($bytes)) {
                throw new BufferException('No room to build the request');
            }
            $length += strlen($bytes);
        };

        $write('PBB1');
        foreach ($traces as $i => $trace) {
            $header = (string) json_encode([
                'id' => $trace['id'],
                'w' => $trace['w'],
                'v' => $trace['v'],
                't' => $trace['t'],
            ]);
            $write(pack('N', strlen($header)) . $header . pack('N', strlen($trace['payload'])));
            $write($trace['payload']);
            unset($traces[$i]['payload'], $trace);
        }
        rewind($body);

        return [$body, $length];
    }
}
