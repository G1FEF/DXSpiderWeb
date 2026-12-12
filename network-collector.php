<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/website-cli.php';
require_once __DIR__ . '/network-snapshot.php';
require_once __DIR__ . '/website-summaries.php';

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
        $snapshot = snapshotNetwork($db, $config, $observations, time());
        if ($dryRun) {
            echo json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
        } else {
            publishNetworkSnapshot($web, $snapshot);
            publishWebsiteSummaries($web, $snapshot, readWebsiteSpots($state));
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
