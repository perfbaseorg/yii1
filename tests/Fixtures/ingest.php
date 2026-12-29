<?php

/*
 * A small ingest for the tests, run with `php -S`. It writes what it received
 * to INGEST_DIR, waits as long as the file `delay` says, and accepts every
 * trace. The file `script` changes the answer:
 *   {"status": 500}                  answer the whole request with this status
 *   {"status": 200, "body": "..."}   answer with this text
 *   {"per": [202, 400, null]}        by the number in the payload "trace-N"
 *   {"all": 429}                     the same status for each trace
 */

declare(strict_types=1);

$directory = (string) getenv('INGEST_DIR');
$body = (string) file_get_contents('php://input');

// Like the real ingest: the limit is on the whole body.
if (strlen($body) > 16 * 1024 * 1024) {
    http_response_code(413);
    exit('Payload too large');
}

if (getenv('INGEST_KEEP')) {
    file_put_contents($directory . '/body.bin', $body);
}

$offset = 4;
$next = function () use ($body, &$offset): string {
    $unpacked = unpack('N', substr($body, $offset, 4));
    $length = $unpacked === false ? -1 : $unpacked[1];
    $part = substr($body, $offset + 4, $length);
    if (strlen($part) !== $length) {
        http_response_code(400);
        exit('short part');
    }
    $offset += 4 + $length;

    return $part;
};

$traces = [];
$numbers = [];
while ($offset < strlen($body)) {
    $json = $next();
    $header = json_decode($json, true);
    $payload = $next();
    $traces[] = ['header' => $header, 'header_json' => $json, 'sha1' => sha1($payload), 'bytes' => strlen($payload)];
    $numbers[] = (int) substr($payload, 6, 10);
}

$record = [
    'magic' => substr($body, 0, 4),
    'body_bytes' => strlen($body),
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $_SERVER['REQUEST_URI'],
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'type' => $_SERVER['CONTENT_TYPE'] ?? '',
    'traces' => $traces,
];
file_put_contents($directory . '/' . sprintf('request-%.6f-%d', microtime(true), getmypid()) . '.json', json_encode($record));

usleep(1000 * (int) @file_get_contents($directory . '/delay'));

$script = json_decode((string) @file_get_contents($directory . '/script'), true) ?: [];
if (isset($script['status'])) {
    http_response_code($script['status']);
    exit($script['body'] ?? 'nope');
}

$results = [];
foreach ($traces as $i => $trace) {
    $status = $script['all'] ?? 202;
    if (isset($script['per'])) {
        $status = $script['per'][$numbers[$i]] ?? null;
    }
    if ($status !== null) {
        $results[] = ['id' => $trace['header']['id'], 'status' => $status];
    }
}

header('Content-Type: application/json');
echo json_encode(['results' => $results]);
