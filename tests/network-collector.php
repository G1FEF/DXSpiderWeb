<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/network-collector.php';

function expectSame(mixed $expected, mixed $actual, string $description): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($description . "\nExpected " . var_export($expected, true)
            . "\nGot " . var_export($actual, true));
    }
}

$now = 1735689600;
$endpoint = ['host' => 'localhost'];
$config = [
    'login' => 'N0TEST',
    'observers' => ['N0OBS' => $endpoint, 'N1OBS' => $endpoint],
    'direct_checks' => [
        'N2DX' => $endpoint + ['collect_users' => true],
        'N4DX' => $endpoint,
        'N5DX' => $endpoint,
        'N6DX' => $endpoint,
    ],
    'software_overrides' => ['N5DX' => 'CCCL'],
    'retention_days' => 1,
];
checkNetworkConfig($config);

$observations = [];
foreach (require __DIR__ . '/fixtures/network-observations.php' as $call => $response) {
    $observations[$call] = [
        'routes' => parseDxRoutes($response['configuration'], $call),
        'version' => parseDxVersion($response['version']),
        'links' => parseDxLinks($response['links']),
        'software' => parseDxWebNodes($response['webnodes']),
        'advertised_users' => parseDxWebNodeUsers($response['webnodes']),
    ];
}

$probeCalls = [];
$probe = static function (string $call, array $endpoint, string $login, bool $needUsers) use (&$probeCalls): array {
    $probeCalls[$call] = $needUsers;
    return match ($call) {
        'N4DX' => ['status' => 'reachable', 'version' => 'v1.57 build 542', 'users' => 4],
        'N5DX' => ['status' => 'unknown', 'version' => null, 'users' => null],
        'N6DX' => ['status' => 'unreachable', 'version' => null, 'users' => null],
        default => throw new RuntimeException("Unexpected direct probe for $call."),
    };
};

$db = networkDatabase(':memory:');
recordNetworkHistory($db, ['N1OBS'], ['N1OBS'], 1, 2, 1, $now - 90000);
recordNetworkHistory($db, ['N0OBS'], ['N0OBS'], 1, 2, 1, $now - 300);
$snapshot = snapshotNetwork($db, $config, $observations, $now, $probe);
$nodes = array_column($snapshot['nodes'], null, 'callsign');

expectSame(['N4DX' => true, 'N5DX' => false, 'N6DX' => true], $probeCalls, 'Direct checks and user-count requests');
expectSame(6, $snapshot['visible_nodes'], 'Only routed nodes count as visible');
expectSame(0, $nodes['N0OBS']['users'], 'An observer’s local zero count wins');
expectSame(null, $nodes['N0OBS']['users_observed_at'], 'Local counts have no advertised timestamp');
expectSame(0, $nodes['N2DX']['users'], 'The newest fresh advertised count can be zero');
expectSame(1735689550, $nodes['N2DX']['users_observed_at'], 'The selected count carries its receipt time');
expectSame(['AR-Cluster', 'observer', '6.6 build 5499'], [
    $nodes['N2DX']['software'], $nodes['N2DX']['software_source'], $nodes['N2DX']['version'],
], 'An identified software family wins over a compatibility report');
expectSame(null, $nodes['N3DX']['users'], 'Expired count leaves users unknown');
expectSame(['CC Cluster', 'peer', null], [
    $nodes['N3DX']['software'], $nodes['N3DX']['software_source'], $nodes['N3DX']['version'],
], 'A typed direct link wins without inheriting another software family’s version');
expectSame([4, null, 'verified', 'missing_route'], [
    $nodes['N4DX']['users'], $nodes['N4DX']['users_observed_at'],
    $nodes['N4DX']['software_source'], $nodes['N4DX']['status'],
], 'A future-dated report is ignored and a successful direct probe fills in the count');
expectSame([7, 'CC Cluster', 'configured'], [
    $nodes['N5DX']['users'], $nodes['N5DX']['software'], $nodes['N5DX']['software_source'],
], 'A route count and explicit software override survive an inconclusive probe');
expectSame(['endpoint_unreachable', null], [
    $nodes['N6DX']['status'], $nodes['N6DX']['first_seen'],
], 'An unsuccessful direct probe does not create node history');
expectSame($now - 300, $nodes['N0OBS']['first_seen'], 'An update preserves first seen');
expectSame($now, $nodes['N0OBS']['last_seen'], 'An update advances last seen');
expectSame([$now - 300, $now], array_column($snapshot['history'], 'observed_at'), 'History retains recent hourly samples');

$snapshot = snapshotNetwork($db, $config, ['N0OBS' => $observations['N0OBS']], $now + 300, $probe);
expectSame(false, $snapshot['observers'][1]['responding'], 'A missing observer is marked down');
expectSame($now, $snapshot['observers'][1]['last_success'], 'A missing observer retains its last success');
expectSame([$now - 300, $now + 300], array_column($snapshot['history'], 'observed_at'), 'Only the latest sample in each hour is published');

// Exercise an upgrade from a real, file-backed history database across collector runs.
$directory = realpath(sys_get_temp_dir()) . '/dxspider-history-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$database = $directory . '/network.sqlite';
$public = $directory . '/network-activity.json';
try {
    $legacy = new PDO('sqlite:' . $database);
    $legacy->exec('CREATE TABLE node_history (callsign TEXT PRIMARY KEY, first_seen INTEGER, last_seen INTEGER)');
    $legacy->exec("INSERT INTO node_history VALUES ('N2DX', 1735689000, $now)");
    $legacy->exec('CREATE TABLE network_history (observed_at INTEGER PRIMARY KEY, visible_nodes INTEGER, responding_observers INTEGER, configured_observers INTEGER)');
    $legacy->exec("INSERT INTO network_history VALUES ($now, 1, 1, 1)");
    unset($legacy);
    publishNetworkSnapshot($directory, ['generated_at' => $now, 'nodes' => array_values($nodes)]);
    $config['direct_checks'] = [];
    $db = networkDatabase($database);
    importPreviousSoftware($db, $public, $config, $now + 900);
    $poll = static function (int $offset, array $routes, array $reports = [], array $links = []) use ($database, $config, $now): array {
        $observation = [
            'routes' => ['N0OBS' => 0] + $routes, 'links' => $links, 'software' => $reports,
            'version' => null, 'advertised_users' => [],
        ];
        $snapshot = snapshotNetwork(networkDatabase($database), $config, ['N0OBS' => $observation], $now + $offset);
        return array_column($snapshot['nodes'], null, 'callsign');
    };
    $retained = $poll(900, []);
    expectSame(['N0OBS', 'N2DX'], array_keys($retained), 'Import only restores software for existing nodes');
    $node = $retained['N2DX'];
    expectSame(['AR-Cluster', 'observer', '6.6 build 5499', 'not_seen', 1735689000, $now, null], [
        $node['software'], $node['software_source'], $node['version'], $node['status'],
        $node['first_seen'], $node['last_seen'], $node['users'],
    ], 'An absent node retains software without refreshing sightings or users');
    $node = $poll(1800, ['N2DX' => null], [], ['N2DX' => ['software' => 'DXSP']])['N2DX'];
    expectSame('AR-Cluster', $node['software'], 'A compatibility hint cannot displace an identified family');
    $node = $poll(2700, ['N2DX' => null], ['N2DX' => reportedDxSoftware('CCCL', null, null)])['N2DX'];
    expectSame(['CC Cluster', null], [$node['software'], $node['version']], 'A change of family discards the old version');
    $poll(3600, ['N2DX' => null], ['N2DX' => reportedDxSoftware('DXSP', '1.57', '939')]);
    $poll(4500, ['N2DX' => null], ['N2DX' => reportedDxSoftware('DXSP', '1.57', '940')]);
    $node = $poll(5400, ['N2DX' => null], [], ['N2DX' => ['software' => 'DXSP']])['N2DX'];
    expectSame('v1.57 build 940', $node['version'], 'A type-only observation retains the newest matching build');
    $node = $poll(4500 + 86400, ['N2DX' => null])['N2DX'];
    expectSame('v1.57 build 940', $node['version'], 'A version at the retention boundary is still valid');
    $node = $poll(4501 + 86400, ['N2DX' => null])['N2DX'];
    expectSame(['DXSpider', null], [$node['software'], $node['version']], 'A type-only poll cannot renew an old build');
    $node = $poll(5401 + 86400, ['N2DX' => null])['N2DX'];
    expectSame([null, null, null], [$node['software'], $node['software_source'], $node['version']],
        'A visible node loses expired software when only routes are received');
    $later = 5402 + 86400;
    $poll($later, ['N2DX' => null], ['N2DX' => reportedDxSoftware('DXSP', '1.57', '941')]);
    $node = $poll($later + 900, ['N2DX' => null], ['N2DX' => reportedDxSoftware('DXSP', '1.57', null)])['N2DX'];
    expectSame('v1.57 build 941', $node['version'], 'A matching release-only report preserves the build');
    $node = $poll($later + 86401, [])['N2DX'];
    expectSame('v1.57', $node['version'], 'The newer release report survives expiration of the build');
    expectSame(false, isset($poll($later + 900 + 86401, [])['N2DX']), 'Unseen nodes expire normally');
    expectSame(0, (int) $db->query('SELECT COUNT(*) FROM node_software')->fetchColumn(), 'Expired nodes leave no software history');
} finally {
    unset($db, $legacy);
    foreach (glob($directory . '/*') as $file) {
        unlink($file);
    }
    rmdir($directory);
}

echo "Network collector regression checks passed.\n";
