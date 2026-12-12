<?php

declare(strict_types=1);

require_once __DIR__ . '/network-protocol.php';

function liveSpotEndpoint(string $state): array
{
    $default = require __DIR__ . '/network-config.php';
    $path = $state . '/network-config.php';
    $private = is_file($path) ? require $path : [];
    $config = $private['live_spots'] ?? $default['live_spots'];
    $call = $config['callsign'] ?? null;
    $login = $config['login'] ?? null;
    $password = $config['password'] ?? '';
    $url = $config['websocket_url'] ?? '';
    $uri = is_string($url) ? parse_url($url) : false;
    $loopback = in_array($uri['host'] ?? '', ['127.0.0.1', '[::1]', 'localhost'], true);

    if (!is_string($call) || !dxCallsign($call) || !is_string($login) || !dxCallsign($login)
        || !is_string($password) || !is_array($uri) || empty($uri['host'])
        || !in_array($uri['scheme'] ?? '', $loopback ? ['wss', 'ws'] : ['wss'], true)
        || isset($uri['user']) || isset($uri['pass']) || isset($uri['query']) || isset($uri['fragment'])
        || !str_ends_with($uri['path'] ?? '', '/ws') || preg_match('/\s/', $url)) {
        throw new RuntimeException('Configure live_spots with the node callsign, login and DXWeb wss:// URL ending in /ws.');
    }
    return ['callsign' => $call, 'websocket_url' => $url, 'login' => $login, 'password' => $password];
}
