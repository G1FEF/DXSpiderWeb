<?php

declare(strict_types=1);

require_once __DIR__ . '/network-polling.php';
require_once __DIR__ . '/network-storage.php';

const DX_ADVERTISED_USERS_MAX_AGE = 7200;
const DX_OBSERVER_CLOCK_TOLERANCE = 300;

function mergeNetworkObservations(array $config, array $observations, array $previous, int $now): array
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
    foreach (array_keys($config['observers']) as $name) {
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

    return [
        'routes' => $routes,
        'links' => $links,
        'observers' => $observers,
        'version' => $version,
        'software' => $software,
        'software_source' => $softwareSource,
        'users' => $users,
        'users_observed_at' => $usersObservedAt,
    ];
}

function snapshotNetwork(
    PDO $db,
    array $config,
    array $observations,
    int $now,
    ?callable $probeNode = null,
): array {
    [
        'routes' => $routes,
        'links' => $links,
        'observers' => $observers,
        'version' => $version,
        'software' => $software,
        'software_source' => $softwareSource,
        'users' => $users,
        'users_observed_at' => $usersObservedAt,
    ] = mergeNetworkObservations($config, $observations, lastObserverSuccesses($db), $now);

    $healthy = array_keys($observations);
    $direct = pollNetworkDirectChecks($config, $routes, $users, $version, count($healthy), $probeNode ?? probeNode(...));
    $seenNodes = array_fill_keys(array_keys($routes + $links), true);
    foreach ($direct as $call => $probe) {
        $users[$call] ??= $probe['users'];
        if ($probe['version'] !== null) {
            $version[$call] = $probe['version'];
            $software[$call] = 'DXSpider';
            $softwareSource[$call] = 'verified';
        }
        if ($probe['status'] === 'reachable') {
            $seenNodes[$call] = true;
        }
    }

    // Only fresh reports may renew stored software. Run direct checks before applying history.
    $reports = [];
    foreach ($software as $call => $family) {
        $reports[$call] = [
            'software' => $family,
            'software_source' => $softwareSource[$call],
            'version' => $version[$call] ?? null,
        ];
    }
    recordNetworkHistory(
        $db, $healthy, array_keys($seenNodes), count($routes), count($observers), $config['retention_days'], $now,
        $reports, $config['software_overrides'] ?? [],
    );
    $history = networkNodeHistory($db);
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

    return [
        'generated_at' => $now,
        'stale_after_seconds' => 900,
        'visible_nodes' => count($routes),
        'observers' => $observers,
        'nodes' => array_values($nodes),
        'history' => recentNetworkHistory($db, $now),
    ];
}
