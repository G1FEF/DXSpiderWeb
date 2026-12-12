<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/update-dxspider.php';
require_once __DIR__ . '/network-protocol.php';

const DX_ADVERTISED_USERS_MAX_AGE = 7200;
const DX_OBSERVER_CLOCK_TOLERANCE = 300;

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

function networkDatabase(string $database): PDO
{
    $db = new PDO('sqlite:' . $database, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS node_history (
            callsign TEXT PRIMARY KEY,
            first_seen INTEGER NOT NULL,
            last_seen INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS observer_history (
            callsign TEXT PRIMARY KEY,
            last_success INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS network_history (
            observed_at INTEGER PRIMARY KEY,
            visible_nodes INTEGER NOT NULL,
            responding_observers INTEGER NOT NULL,
            configured_observers INTEGER NOT NULL
        );
        SQL);
    return $db;
}

function snapshotNetwork(PDO $db, array $config, array $observations, int $now): array
{
    $routes = [];
    $links = [];
    $observers = [];
    $version = [];
    $software = [];
    $softwareSource = [];
    $softwareOverrides = $config['software_overrides'] ?? [];
    $reference = $softwareOverrides + require __DIR__ . '/network-software-reference.php';
    $softwareReports = [];
    $nonSpiderPeers = [];
    $untypedBuilds = [];
    $users = [];
    $localUsers = [];
    $advertisedUsers = [];
    $usersObservedAt = [];
    $direct = [];
    $previous = $db->query('SELECT callsign, last_success FROM observer_history')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($config['observers'] as $name => $endpoint) {
        $result = $observations[$name] ?? null;
        $observers[] = [
            'callsign' => $name,
            'responding' => $result !== null,
            'last_success' => $result !== null ? $now : ($previous[$name] ?? null),
            'visible_nodes' => $result !== null ? count($result['routes']) : null,
            'version' => $result['version'] ?? null,
        ];
        if ($result === null) {
            continue;
        }
        if ($result['version'] !== null) {
            $version[$name] = $result['version'];
            $software[$name] = 'DXSpider';
            $softwareSource[$name] = 'verified';
        }
        foreach ($result['software'] as $call => $reported) {
            if ($reported['software'] === null) {
                $untypedBuilds[$call] ??= $reported['version'];
            } else {
                $softwareReports[$call][$reported['software']] ??= $reported['version'];
            }
        }
        foreach ($result['routes'] as $call => $count) {
            $routes[$call][] = $name;
            $users[$call] ??= $count;
            if ($call === $name && $count !== null) {
                $localUsers[$call] = $count;
            }
        }
        foreach ($result['advertised_users'] as $call => $report) {
            $seen = $report['seen'];
            if ($seen >= $now - DX_ADVERTISED_USERS_MAX_AGE
                && $seen <= $now + DX_OBSERVER_CLOCK_TOLERANCE
                && $seen > ($advertisedUsers[$call]['seen'] ?? 0)) {
                $advertisedUsers[$call] = $report;
            }
        }
        foreach ($result['links'] as $call => $link) {
            $links[$call][] = ['observer' => $name, ...$link];
            if ($link['software'] !== 'DXSP') {
                $nonSpiderPeers[$call] ??= DX_SOFTWARE_NAMES[$link['software']];
            }
        }
    }

    foreach (array_unique([...array_keys($routes), ...array_keys($softwareReports), ...array_keys($links)]) as $call) {
        if (isset($software[$call])) {
            continue;
        }
        $reports = $softwareReports[$call] ?? [];
        $namedReport = array_key_first(array_diff_key($reports, ['DXSpider' => true]));
        // Exact identities outrank a generic DXSpider route or link hint.
        if (isset($softwareOverrides[$call])) {
            $family = DX_SOFTWARE_NAMES[$softwareOverrides[$call]];
            $source = 'configured';
        } elseif (isset($nonSpiderPeers[$call])) {
            $family = $nonSpiderPeers[$call];
            $source = 'peer';
        } elseif ($namedReport !== null) {
            $family = $namedReport;
            $source = 'observer';
        } elseif (isset($reference[$call])) {
            $family = DX_SOFTWARE_NAMES[$reference[$call]];
            $source = 'reference';
        } elseif (array_key_exists('DXSpider', $reports) || isset($links[$call])) {
            $family = 'DXSpider';
            $source = 'compatibility';
        } else {
            continue;
        }
        $software[$call] = $family;
        $softwareSource[$call] = $source;
        $version[$call] = $reports[$family] ?? ($family === 'DXSpider' ? ($untypedBuilds[$call] ?? null) : null);
    }

    foreach ($advertisedUsers as $call => $report) {
        if (!isset($localUsers[$call])) {
            $users[$call] = $report['count'];
            $usersObservedAt[$call] = $report['seen'];
        }
    }
    $users = $localUsers + $users;

    $healthy = array_keys($observations);
    foreach ($config['direct_checks'] as $call => $endpoint) {
        $needUsers = !isset($users[$call]);
        if (count($routes[$call] ?? []) < count($healthy)
            || (($endpoint['collect_version'] ?? false) && !isset($version[$call]))
            || (($endpoint['collect_users'] ?? false) && $needUsers)) {
            $direct[$call] = probeNode($call, $endpoint, $config['login'], $needUsers);
            $users[$call] ??= $direct[$call]['users'];
            if ($direct[$call]['version'] !== null) {
                $version[$call] = $direct[$call]['version'];
                $software[$call] = 'DXSpider';
                $softwareSource[$call] = 'verified';
            }
        }
    }

    $db->beginTransaction();
    try {
        $seen = $db->prepare(<<<'SQL'
            INSERT INTO node_history (callsign, first_seen, last_seen) VALUES (?, ?, ?)
            ON CONFLICT(callsign) DO UPDATE SET last_seen = excluded.last_seen
            SQL);
        $observed = $db->prepare(<<<'SQL'
            INSERT INTO observer_history (callsign, last_success) VALUES (?, ?)
            ON CONFLICT(callsign) DO UPDATE SET last_success = excluded.last_success
            SQL);
        foreach ($healthy as $name) {
            $observed->execute([$name, $now]);
        }
        foreach (array_unique([...array_keys($routes), ...array_keys($links), ...array_keys($direct)]) as $call) {
            if (isset($routes[$call]) || isset($links[$call]) || ($direct[$call]['status'] ?? null) === 'reachable') {
                $seen->execute([$call, $now, $now]);
            }
        }
        $sample = $db->prepare('INSERT OR REPLACE INTO network_history VALUES (?, ?, ?, ?)');
        $sample->execute([$now, count($routes), count($healthy), count($observers)]);
        $cutoff = $now - $config['retention_days'] * 86400;
        $db->prepare('DELETE FROM network_history WHERE observed_at < ?')->execute([$cutoff]);
        $db->prepare('DELETE FROM node_history WHERE last_seen < ?')->execute([$cutoff]);
        $db->commit();
    } catch (Throwable $problem) {
        $db->rollBack();
        throw $problem;
    }

    $history = $db->query('SELECT * FROM node_history ORDER BY callsign')->fetchAll(PDO::FETCH_ASSOC);
    $nodes = [];
    foreach ($history as $entry) {
        $call = $entry['callsign'];
        $visible = $routes[$call] ?? [];
        $missing = array_values(array_diff($healthy, $visible));
        $probe = $direct[$call]['status'] ?? null;
        $status = match (true) {
            $missing === [] => 'visible',
            $visible !== [] || isset($links[$call]) || $probe === 'reachable' => 'missing_route',
            $probe === 'unreachable' => 'endpoint_unreachable',
            default => 'not_seen',
        };
        $nodes[$call] = [
            ...$entry,
            'status' => $status,
            'seen_by' => $visible,
            'missing_from' => $missing,
            'users' => $users[$call] ?? null,
            'users_observed_at' => $usersObservedAt[$call] ?? null,
            'software' => $software[$call] ?? null,
            'software_source' => $softwareSource[$call] ?? null,
            'version' => $version[$call] ?? null,
            'direct_check' => $probe,
            'links' => $links[$call] ?? [],
        ];
    }

    // Include configured checks that have yet to see the node online, without inventing a timestamp.
    foreach ($direct as $call => $probe) {
        if (!isset($nodes[$call])) {
            $nodes[$call] = [
                'callsign' => $call, 'first_seen' => null, 'last_seen' => null,
                'status' => $probe['status'] === 'unreachable' ? 'endpoint_unreachable' : 'not_seen',
                'seen_by' => [], 'missing_from' => $healthy, 'users' => null, 'users_observed_at' => null,
                'software' => null, 'software_source' => null, 'version' => null, 'direct_check' => $probe['status'], 'links' => [],
            ];
        }
    }
    ksort($nodes);

    $recent = $db->prepare(<<<'SQL'
        SELECT observed_at, visible_nodes, responding_observers, configured_observers
        FROM (
            SELECT *, ROW_NUMBER() OVER (PARTITION BY observed_at / 3600 ORDER BY observed_at DESC) AS latest
            FROM network_history WHERE observed_at >= ?
        ) WHERE latest = 1 ORDER BY observed_at
        SQL);
    $recent->execute([$now - 86400]);
    return [
        'generated_at' => $now,
        'stale_after_seconds' => 900,
        'visible_nodes' => count($routes),
        'observers' => $observers,
        'nodes' => array_values($nodes),
        'history' => $recent->fetchAll(PDO::FETCH_ASSOC),
    ];
}

function publishNetworkSnapshot(string $web, array $snapshot): void
{
    $data = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    $temporary = tempnam($web, '.dxspider-network-');
    if ($temporary === false) {
        throw new RuntimeException('Could not create a temporary snapshot in the web directory.');
    }
    try {
        if (dirname($temporary) !== $web || file_put_contents($temporary, $data) !== strlen($data)
            || !chmod($temporary, 0644) || !rename($temporary, $web . '/network-activity.json')) {
            throw new RuntimeException('Could not publish the complete network snapshot.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function collectNetwork(array $args): int
{
    if (PHP_VERSION_ID < 80400 || !extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('PHP 8.4 CLI with PDO SQLite is required.');
    }
    [$dryRun, $web, $state] = websiteCliOptions($args, 'network-collector.php', findWebsiteCheckout());
    $web = realpath($web);
    if ($web === false || !is_dir($web) || (!$dryRun && !is_writable($web))) {
        throw new RuntimeException('Use an existing web directory the collector can write to.');
    }
    if (!isDeploymentWebRoot($web, findWebsiteCheckout())) {
        throw new RuntimeException('Use the live web directory outside the tracked website source.');
    }
    $state = updaterStateDirectory($state);
    if (insideDirectory($state, $web)) {
        throw new RuntimeException('Keep the network database and configuration outside the web root.');
    }

    $lock = acquireUpdaterLock($state);
    if ($lock === null) {
        return 0;
    }

    try {
        $siteConfig = $state . '/network-config.php';
        $config = require (is_file($siteConfig) ? $siteConfig : __DIR__ . '/network-config.php');
        checkNetworkConfig($config);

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
        $db = $dryRun ? networkDatabase(':memory:') : networkDatabase($state . '/network.sqlite');
        $snapshot = snapshotNetwork($db, $config, $observations, time());
        if ($dryRun) {
            echo json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
        } else {
            publishNetworkSnapshot($web, $snapshot);
        }
        return 0;
    } finally {
        fclose($lock);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        exit(collectNetwork(array_slice($argv, 1)));
    } catch (Throwable $problem) {
        fwrite(STDERR, 'DXSpider network collector: ' . $problem->getMessage() . "\n");
        exit(1);
    }
}
