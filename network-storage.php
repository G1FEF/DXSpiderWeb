<?php

declare(strict_types=1);

function networkDatabase(string $database): PDO
{
    $db = new PDO('sqlite:' . $database, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec(<<<'SQL'
        PRAGMA foreign_keys = ON;
        CREATE TABLE IF NOT EXISTS node_history (
            callsign TEXT PRIMARY KEY,
            first_seen INTEGER NOT NULL,
            last_seen INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS node_software (
            callsign TEXT PRIMARY KEY REFERENCES node_history(callsign) ON DELETE CASCADE,
            software TEXT NOT NULL,
            software_source TEXT NOT NULL,
            software_at INTEGER NOT NULL,
            release TEXT,
            release_at INTEGER,
            build TEXT,
            build_at INTEGER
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

function lastObserverSuccesses(PDO $db): array
{
    return $db->query('SELECT callsign, last_success FROM observer_history')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function recordNetworkHistory(
    PDO $db,
    array $healthy,
    array $seenNodes,
    int $visibleNodes,
    int $observerCount,
    int $retentionDays,
    int $now,
    array $softwareReports = [],
    array $softwareOverrides = [],
): void {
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
        foreach ($seenNodes as $call) {
            $seen->execute([$call, $now, $now]);
        }
        $sample = $db->prepare('INSERT OR REPLACE INTO network_history VALUES (?, ?, ?, ?)');
        $sample->execute([$now, $visibleNodes, count($healthy), $observerCount]);
        $cutoff = $now - $retentionDays * 86400;
        $db->prepare('DELETE FROM network_history WHERE observed_at < ?')->execute([$cutoff]);
        $db->prepare('DELETE FROM node_history WHERE last_seen < ?')->execute([$cutoff]);
        recordNodeSoftware($db, $softwareReports, $softwareOverrides, $now, $cutoff);
        $db->commit();
    } catch (Throwable $problem) {
        $db->rollBack();
        throw $problem;
    }
}

function recordNodeSoftware(PDO $db, array $reports, array $overrides, int $now, int $cutoff): void
{
    $db->prepare('DELETE FROM node_software WHERE software_at < ?')->execute([$cutoff]);
    $db->prepare('UPDATE node_software SET release = NULL, release_at = NULL WHERE release_at < ?')
        ->execute([$cutoff]);
    $db->prepare('UPDATE node_software SET build = NULL, build_at = NULL WHERE build_at < ?')
        ->execute([$cutoff]);

    $remove = $db->prepare('DELETE FROM node_software WHERE callsign = ?');
    $save = $db->prepare(<<<'SQL'
        INSERT OR REPLACE INTO node_software
            (callsign, software, software_source, software_at, release, release_at, build, build_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        SQL);
    $previous = $db->query(<<<'SQL'
        SELECT callsign, software, software_source, release, release_at, build, build_at
        FROM node_history LEFT JOIN node_software USING (callsign)
        SQL)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($previous as $node) {
        $call = $node['callsign'];
        // Removing an override or opting out of a reference must take effect immediately.
        if (($node['software_source'] === 'configured' && !isset($overrides[$call]))
            || ($node['software_source'] === 'reference' && array_key_exists($call, $overrides))) {
            $remove->execute([$call]);
            $node['software'] = null;
        }
        if (!isset($reports[$call])) {
            continue;
        }
        $report = $reports[$call];
        // Reports may include just a release, just a build, or both.
        $parts = explode('build ', $report['version'] ?? '', 2);
        $release = trim($parts[0]) ?: null;
        $build = $parts[1] ?? null;
        $releaseAt = $release === null ? null : $now;
        $buildAt = $build === null ? null : $now;
        // A generic DXSP peer link alone cannot identify a change of software.
        if ($report['software_source'] === 'compatibility' && $node['software'] !== null
            && $node['software'] !== 'DXSpider' && $release === null) {
            continue;
        }
        if ($node['software'] === $report['software']) {
            if ($release === null && ($build === null || $build === $node['build'])) {
                $release = $node['release'];
                $releaseAt = $node['release_at'];
            }
            if ($build === null && $release === $node['release']) {
                $build = $node['build'];
                $buildAt = $node['build_at'];
            }
        }
        $save->execute([$call, $report['software'], $report['software_source'], $now,
            $release, $releaseAt, $build, $buildAt]);
    }
}

function networkNodeHistory(PDO $db): array
{
    return $db->query(<<<'SQL'
        SELECT callsign, first_seen, last_seen, software, software_source,
               CASE WHEN build IS NULL THEN release
                    WHEN release IS NULL THEN 'build ' || build
                    ELSE release || ' build ' || build END AS version
        FROM node_history LEFT JOIN node_software USING (callsign)
        ORDER BY callsign
        SQL)->fetchAll(PDO::FETCH_ASSOC);
}

function recentNetworkHistory(PDO $db, int $now): array
{
    $recent = $db->prepare(<<<'SQL'
        SELECT observed_at, visible_nodes, responding_observers, configured_observers
        FROM (
            SELECT *, ROW_NUMBER() OVER (PARTITION BY observed_at / 3600 ORDER BY observed_at DESC) AS latest
            FROM network_history WHERE observed_at >= ?
        ) WHERE latest = 1 ORDER BY observed_at
        SQL);
    $recent->execute([$now - 86400]);
    return $recent->fetchAll(PDO::FETCH_ASSOC);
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
