<?php

declare(strict_types=1);

require_once __DIR__ . '/network-protocol.php';

/** Allow plain WebSockets to numeric private addresses and loopback. */
function isPrivateDxWebHost(string $host): bool
{
    if (in_array($host, ['localhost', '[::1]'], true)) {
        return true;
    }

    $address = trim($host, '[]');
    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        [$first, $second] = array_map('intval', explode('.', $address));
        return $first === 10 || $first === 127
            || ($first === 172 && $second >= 16 && $second <= 31)
            || ($first === 192 && $second === 168);
    }
    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        return (ord(inet_pton($address)[0]) & 0xfe) === 0xfc;
    }
    return false;
}

function liveSpotEndpoint(string $state): array
{
    $default = require __DIR__ . '/network-config.php';
    $path = $state . '/network-config.php';
    $private = is_file($path) ? require $path : [];
    $config = $private['live_spots'] ?? $default['live_spots'];
    $call = $config['callsign'] ?? null;
    $title = $config['title'] ?? '';
    if (!is_string($title)) {
        throw new RuntimeException('The live_spots title must be a string.');
    }
    $login = $config['login'] ?? null;
    $password = $config['password'] ?? '';
    $url = $config['websocket_url'] ?? '';
    $uri = is_string($url) ? parse_url($url) : false;
    $privateHost = isPrivateDxWebHost($uri['host'] ?? '');

    if (!is_string($call) || !dxCallsign($call) || !is_string($login) || !dxCallsign($login)
        || !is_string($password) || !is_array($uri) || empty($uri['host'])
        || !in_array($uri['scheme'] ?? '', $privateHost ? ['wss', 'ws'] : ['wss'], true)
        || isset($uri['user']) || isset($uri['pass']) || isset($uri['query']) || isset($uri['fragment'])
        || !str_ends_with($uri['path'] ?? '', '/ws') || preg_match('/\s/', $url)) {
        throw new RuntimeException('Configure live_spots with the node callsign, login and a DXWeb URL ending in /ws. Use wss:// or a private IP address with ws://.');
    }
    return [
        'callsign' => $call, 'title' => trim($title), 'websocket_url' => $url, 'login' => $login, 'password' => $password,
    ];
}
