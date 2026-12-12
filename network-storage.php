<?php

declare(strict_types=1);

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
        $db->commit();
    } catch (Throwable $problem) {
        $db->rollBack();
        throw $problem;
    }
}

function networkNodeHistory(PDO $db): array
{
    return $db->query('SELECT * FROM node_history ORDER BY callsign')->fetchAll(PDO::FETCH_ASSOC);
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
