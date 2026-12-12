<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('zlib.output_compression', '0');
header('Content-Type: text/event-stream; charset=UTF-8');
header('Cache-Control: no-store, no-transform');
header('X-Accel-Buffering: no');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}

function sendSavedSpots(?string $state): void
{
    $payload = null;
    if ($state !== null) {
        $history = @file_get_contents($state . '/live-spots-history.json', false, null, 0, 262144);
        if ($history !== false) {
            $saved = json_decode($history, true);
            $payload = $saved['payload'] ?? null;
        }
    }
    if (is_array($payload)) {
        $payload['stale'] = true;
        echo "event: snapshot\ndata: ", json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE), "\n\n";
    } else {
        echo "event: unavailable\ndata: {}\n\n";
    }
    flush();
}

while (ob_get_level() > 0 && @ob_end_flush()) {
}
echo "retry: 3000\n\n";
flush();

$state = realpath(getenv('DXSPIDER_STATE_DIRECTORY', true) ?: dirname(__DIR__) . '/.dxspider-state');
$web = realpath(__DIR__);
if ($state === false || !is_dir($state) || $state === $web || str_starts_with($state, $web . DIRECTORY_SEPARATOR)) {
    sendSavedSpots(null);
    exit;
}

$stream = @stream_socket_client('unix://' . $state . '/live-spots.sock', $error, $message, 1);
if ($stream === false) {
    sendSavedSpots($state);
    exit;
}

// Bound each PHP request. EventSource reconnects and immediately receives the current list.
set_time_limit(0);
stream_set_timeout($stream, 12);
$deadline = hrtime(true) + 25_000_000_000;
try {
    while (hrtime(true) < $deadline && !connection_aborted()) {
        $data = fread($stream, 8192);
        if ($data === false || $data === '') {
            echo "\n\n";
            sendSavedSpots($state);
            return;
        }
        echo $data;
        flush();
    }
    echo "retry: 100\nevent: reconnect\ndata: {}\n\n";
    flush();
} finally {
    fclose($stream);
}
