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

echo "Network collector regression checks passed.\n";
