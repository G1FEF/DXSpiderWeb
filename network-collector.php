<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/website-cli.php';
require_once __DIR__ . '/network-snapshot.php';
require_once __DIR__ . '/website-summaries.php';

/** Recover the last pre-upgrade poll once, using its original timestamp. */
function importPreviousSoftware(PDO $db, string $path, array $config, int $now): void
{
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() !== 0) {
        return;
    }
    $lastPoll = (int) $db->query('SELECT MAX(observed_at) FROM network_history')->fetchColumn();
    $cutoff = $now - $config['retention_days'] * 86400;
    $snapshot = $lastPoll >= $cutoff && $lastPoll <= $now ? readWebsiteSnapshot($path) : null;
    $reports = [];
    if (($snapshot['generated_at'] ?? null) === $lastPoll && is_array($snapshot['nodes'] ?? null)) {
        foreach ($snapshot['nodes'] as $node) {
            $call = $node['callsign'] ?? null;
            $version = $node['version'] ?? null;
            if (!is_string($call) || !dxCallsign($call)
                || !in_array($node['software'] ?? null, DX_SOFTWARE_NAMES, true)
                || !in_array($node['software_source'] ?? null, ['verified', 'configured', 'peer', 'observer', 'reference', 'compatibility'], true)
                || ($version !== null && (!is_string($version) || !preg_match('/\A(?:v?[0-9.-]+(?: build [0-9]+)?|build [0-9]+)\z/', $version)))) {
                continue;
            }
            $reports[$call] = $node + ['version' => null];
        }
    }
    $db->beginTransaction();
    try {
        if ($reports !== []) {
            recordNodeSoftware($db, $reports, $config['software_overrides'] ?? [], $lastPoll, $cutoff);
        }
        $db->exec('PRAGMA user_version = 1');
        $db->commit();
    } catch (Throwable $problem) {
        $db->rollBack();
        throw $problem;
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

        $observations = pollNetworkObservers($config);
        $db = $dryRun ? networkDatabase(':memory:') : networkDatabase($state . '/network.sqlite');
        $now = time();
        if (!$dryRun) {
            importPreviousSoftware($db, $web . '/network-activity.json', $config, $now);
        }
        $snapshot = snapshotNetwork($db, $config, $observations, $now);
        if ($dryRun) {
            echo json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
        } else {
            publishNetworkSnapshot($web, $snapshot);
            publishWebsiteSummaries($web, $snapshot);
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
