<?php

declare(strict_types=1);

require_once __DIR__ . '/website-cli.php';

function readWebsiteSnapshot(string $path): ?array
{
    $contents = is_file($path) ? @file_get_contents($path) : false;
    $decoded = $contents === false ? null : json_decode($contents, true);
    return is_array($decoded) ? $decoded : null;
}

function readWebsiteSpots(string $state): ?array
{
    $history = readWebsiteSnapshot($state . '/live-spots-history.json');
    return is_array($history['payload'] ?? null) ? $history['payload'] : null;
}

function escapeSummary(string $content): string
{
    return htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function summaryTime(int $timestamp): string
{
    return '<time dir="ltr" datetime="' . gmdate('Y-m-d\TH:i:s\Z', $timestamp) . '">'
        . gmdate('Y-m-d H:i', $timestamp) . '</time>';
}

function summaryList(array $items): string
{
    return $items === [] ? '' : "\n      <ul><li>" . implode("</li>\n        <li>", $items) . '</li></ul>';
}

function activitySummary(array $snapshot, array $text): string
{
    $observers = $snapshot['observers'];
    $responding = count(array_filter($observers, static fn (array $observer): bool => !empty($observer['responding'])));
    return '<p>' . strtr(escapeSummary($text['overview']), [
        '{nodes}' => (string) $snapshot['visible_nodes'],
        '{responding}' => (string) $responding,
        '{total}' => (string) count($observers),
    ]) . '</p>';
}

function softwareSummary(array $snapshot, array $text): string
{
    $counts = [];
    $other = 0;
    foreach ($snapshot['nodes'] as $node) {
        $software = is_string($node['software'] ?? null) ? trim($node['software']) : '';
        if ($software === '' || strcasecmp($software, 'unknown') === 0) {
            $other++;
        } else {
            $counts[$software] = ($counts[$software] ?? 0) + 1;
        }
    }
    if ($counts === [] && $other === 0) {
        return '<p>' . escapeSummary($text['software_empty']) . '</p>';
    }
    ksort($counts);
    arsort($counts, SORT_NUMERIC);
    $items = [];
    foreach ($counts as $software => $count) {
        $items[] = '<bdi>' . escapeSummary((string) $software) . "</bdi> · $count";
    }
    if ($other > 0) {
        $items[] = escapeSummary($text['software_other']) . " · $other";
    }
    return '<p>' . escapeSummary($text['software_total']) . ' · ' . count($snapshot['nodes']) . '</p>'
        . summaryList($items);
}

function spotsSummary(array $snapshot, array $text): string
{
    $items = [];
    foreach (array_slice($snapshot['spots'], 0, 5) as $spot) {
        $frequency = $spot['frequency_khz'] ?? null;
        if (!is_string($spot['dx'] ?? null) || !is_numeric($frequency) || (float) $frequency <= 0) {
            continue;
        }
        $items[] = '<bdi dir="ltr">' . escapeSummary($spot['dx']) . '</bdi> · <bdi dir="ltr">'
            . escapeSummary((string) $frequency) . ' kHz</bdi>';
    }
    return $items === [] ? '<p>' . escapeSummary($text['spots_empty']) . '</p>' : summaryList($items);
}

function publishWebsiteSummaries(string $web, ?array $network, ?array $spots): void
{
    $sources = [];
    if (is_int($network['generated_at'] ?? null) && $network['generated_at'] > 0
        && is_int($network['visible_nodes'] ?? null) && is_array($network['nodes'] ?? null)
        && is_array($network['observers'] ?? null)) {
        $sources['network-activity'] = ['activity', $network, $network['generated_at'], activitySummary(...)];
        $sources['network-software'] = ['software', $network, $network['generated_at'], softwareSummary(...)];
    }
    if (is_int($spots['captured_at'] ?? null) && $spots['captured_at'] > 0
        && is_string($spots['node'] ?? null) && is_array($spots['spots'] ?? null)) {
        $sources['live-spots'] = ['spots', $spots, $spots['captured_at'], spotsSummary(...)];
    }

    foreach ($sources as $stem => [$kind, $snapshot, $timestamp, $render]) {
        foreach (glob("$web/$stem*.html") ?: [] as $page) {
            if (is_link($page) || !preg_match("/\\A$stem(?:-[a-z]{2,3}(?:-[a-z]{2,8})?)?\\.html\\z/", basename($page))) {
                continue;
            }
            $html = file_get_contents($page);
            if ($html === false) {
                throw new RuntimeException("Could not read $page for its published summary.");
            }
            $pattern = '~(<!-- snapshot-summary:start -->).*?(<!-- snapshot-summary:end -->)~s';
            if (!preg_match($pattern, $html) || !preg_match(
                '~<script type="application/json" id="' . $kind . '-text">(.*?)</script>~s', $html, $match,
            )) {
                continue;
            }
            $text = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
            $title = escapeSummary($text['published_snapshot']);
            $date = summaryTime($timestamp);
            $label = $kind === 'spots'
                ? strtr(escapeSummary($text['spots_from']), [
                    '{node}' => '<bdi dir="ltr">' . escapeSummary($snapshot['node']) . '</bdi>',
                    '{date}' => $date,
                ])
                : str_replace('{date}', $date, escapeSummary($text['captured']));
            $body = $render($snapshot, $text);
            $updated = preg_replace_callback($pattern, static fn (array $markers): string =>
                $markers[1] . "\n  <section class=\"wrap snapshot-summary\" aria-labelledby=\"published-snapshot\">\n"
                . "    <h2 id=\"published-snapshot\">$title</h2>\n    <p>$label</p>\n    $body\n  </section>\n  " . $markers[2],
                $html, 1,
            );
            if ($updated !== null && $updated !== $html) {
                replacePage($page, $html, $updated);
            }
        }
    }
}
