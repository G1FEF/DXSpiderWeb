<?php

declare(strict_types=1);

require_once __DIR__ . '/network-protocol.php';

function checkNetworkConfig(array $config): void
{
    if (!is_string($config['login'] ?? null) || !dxCallsign($config['login'])
        || !is_array($config['observers'] ?? null) || $config['observers'] === []
        || !is_array($config['direct_checks'] ?? null)
        || !is_array($config['software_overrides'] ?? [])
        || !is_int($config['retention_days'] ?? null)
        || $config['retention_days'] < 1 || $config['retention_days'] > 365) {
        throw new RuntimeException('Check the login, observers, direct_checks, software_overrides and retention_days in network-config.php.');
    }

    foreach ($config['software_overrides'] ?? [] as $call => $code) {
        if (!is_string($call) || !dxCallsign($call) || ($code !== null && (!is_string($code) || !isset(DX_SOFTWARE_NAMES[$code])))) {
            throw new RuntimeException('Each software override must use an exact node callsign and a supported software code or null.');
        }
    }

    foreach ([$config['observers'], $config['direct_checks']] as $endpoints) {
        foreach ($endpoints as $call => $endpoint) {
            if (!is_string($call) || !dxCallsign($call) || !is_array($endpoint)) {
                throw new RuntimeException('Each configured endpoint must be keyed by its expected DXSpider node callsign.');
            }
            $host = $endpoint['host'] ?? null;
            $port = $endpoint['port'] ?? 7300;
            $login = $endpoint['login'] ?? $config['login'];
            if (!is_string($host) || !(filter_var($host, FILTER_VALIDATE_IP)
                    || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
                || !is_int($port) || $port < 1 || $port > 65535
                || !is_bool($endpoint['collect_node_versions'] ?? false)
                || !is_bool($endpoint['collect_version'] ?? false)
                || !is_bool($endpoint['collect_users'] ?? false)
                || !is_string($login) || !dxCallsign($login)) {
                throw new RuntimeException("Invalid host, port or login for $call.");
            }
        }
    }
}

function pollObserver(string $call, array $endpoint, string $login): array
{
    $session = new DxSpiderSession($call, $endpoint, $login);
    try {
        $routes = parseDxRoutes($session->command('show/configuration all'), $call);
        $version = null;
        $links = [];
        $software = [];
        $advertisedUsers = [];
        try {
            $version = parseDxVersion($session->command('show/version'));
            $links = parseDxLinks($session->command('links'));
            if ($endpoint['collect_node_versions'] ?? false) {
                $response = $session->command('show/webnodes');
                $software = parseDxWebNodes($response);
                $advertisedUsers = parseDxWebNodeUsers($response);
                if ($software === null) {
                    $software = [];
                    foreach (array_chunk(array_keys($routes), 25) as $calls) {
                        $response = $session->command('show/node ' . implode(' ', $calls));
                        if (!preg_match('/^Node Call\s+Sort\s+Version\s*$/m', $response)) {
                            fwrite(STDERR, "$call did not provide software data. Install show/webnodes or use a login permitted to run show/node.\n");
                            break;
                        }
                        $software += parseDxNodeSoftware($response);
                    }
                }
            }
        } catch (RuntimeException $problem) {
            fwrite(STDERR, "$call optional statistics: {$problem->getMessage()}\n");
        }
        return [
            'routes' => $routes, 'version' => $version, 'links' => $links,
            'software' => $software, 'advertised_users' => $advertisedUsers,
        ];
    } finally {
        $session->close();
    }
}

function probeNode(string $call, array $endpoint, string $login, bool $needUsers): array
{
    try {
        $session = new DxSpiderSession($call, $endpoint, $login);
        try {
            $version = parseDxVersion($session->command('show/version'));
            $users = null;
            if ($needUsers) {
                try {
                    $users = parseDxLocalUsers($session->command('show/cluster'));
                } catch (RuntimeException $problem) {
                    fwrite(STDERR, "$call local user count: {$problem->getMessage()}\n");
                }
            }
            return ['status' => 'reachable', 'version' => $version, 'users' => $users];
        } finally {
            $session->close();
        }
    } catch (DxEndpointUnreachable) {
        return ['status' => 'unreachable', 'version' => null, 'users' => null];
    } catch (RuntimeException $problem) {
        fwrite(STDERR, "$call direct check: {$problem->getMessage()}\n");
        return ['status' => 'unknown', 'version' => null, 'users' => null];
    }
}

function pollNetworkObservers(array $config): array
{
    $observations = [];
    foreach ($config['observers'] as $call => $endpoint) {
        try {
            $observations[$call] = pollObserver($call, $endpoint, $config['login']);
        } catch (RuntimeException $problem) {
            fwrite(STDERR, "$call observer failed: {$problem->getMessage()}\n");
        }
    }
    if ($observations === []) {
        throw new RuntimeException('No observer completed a poll. The previous public snapshot was retained.');
    }
    return $observations;
}

function pollNetworkDirectChecks(
    array $config,
    array $routes,
    array $users,
    array $version,
    int $observerCount,
    callable $probeNode,
): array {
    $direct = [];
    foreach ($config['direct_checks'] as $call => $endpoint) {
        $needUsers = !isset($users[$call]);
        if (count($routes[$call] ?? []) < $observerCount
            || (($endpoint['collect_version'] ?? false) && !isset($version[$call]))
            || (($endpoint['collect_users'] ?? false) && $needUsers)) {
            $direct[$call] = $probeNode($call, $endpoint, $config['login'], $needUsers);
        }
    }
    return $direct;
}
