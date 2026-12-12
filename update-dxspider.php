<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const MOJO_REPOSITORY = 'https://github.com/EA3CV/dxspider.git';
const LINK_HOSTS = [
    'github.com',
    'wiki.dxcluster.org',
    'wiki.dxspider.net',
    'mailman.hamserve.uk',
];

function git(string ...$arguments): string
{
    $command = [
        'git', '-c', 'credential.helper=', '-c', 'core.hooksPath=/dev/null',
        '-c', 'http.lowSpeedLimit=1024', '-c', 'http.lowSpeedTime=30',
        ...$arguments,
    ];
    $errors = tmpfile();
    if ($errors === false) {
        throw new RuntimeException('Could not create a Git error log.');
    }

    try {
        $environment = getenv();
        $environment['GIT_TERMINAL_PROMPT'] = '0';
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errors], $pipes, null, $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start Git.');
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        if ($status !== 0 || $output === false) {
            rewind($errors);
            throw new RuntimeException('Git failed: ' . trim((string) stream_get_contents($errors)));
        }
        return trim($output);
    } finally {
        fclose($errors);
    }
}

function readMojoVersion(string $repository): array
{
    if (!is_file($repository . '/HEAD')) {
        git('init', '--bare', $repository);
    }
    git(
        '--git-dir=' . $repository, 'fetch', '--quiet', '--prune', '--prune-tags', '--tags',
        MOJO_REPOSITORY, '+refs/heads/mojo:refs/remotes/github/mojo',
    );
    // The DXSpider runtime uses git describe --long to derive the build number.
    $description = git('--git-dir=' . $repository, 'describe', '--long', 'refs/remotes/github/mojo');
    if (!preg_match('/\A(\d+\.\d+(?:\.\d+)?)-(\d+)-g[0-9a-f]+\z/', $description, $version)) {
        throw new RuntimeException("Unexpected Mojo version: $description");
    }
    return ["v{$version[1]}", $version[2]];
}

function checkHttpsUrl(string $url): void
{
    $parts = parse_url($url);
    if ($parts === false || ($parts['scheme'] ?? '') !== 'https'
        || !in_array(strtolower($parts['host'] ?? ''), LINK_HOSTS, true)
        || isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? 443) !== 443) {
        throw new RuntimeException("HTTPS destination requires manual review: $url");
    }
}

/** Check the final destination and return a new href only for a verified permanent move. */
function checkLink(string $original): ?string
{
    $url = $original;
    $permanent = true;
    $visited = [];
    $originalFragment = parse_url($original, PHP_URL_FRAGMENT);
    for ($hop = 0; $hop <= 5; $hop++) {
        checkHttpsUrl($url);
        if (isset($visited[$url])) {
            throw new RuntimeException("Redirect loop at $url");
        }
        $visited[$url] = true;

        $request = curl_init($url);
        curl_setopt_array($request, [
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_USERAGENT => 'DXSpider homepage link checker/1.0',
            CURLOPT_WRITEFUNCTION => static fn (CurlHandle $handle, string $data): int => strlen($data),
        ]);
        if (curl_exec($request) === false) {
            throw new RuntimeException(curl_error($request));
        }
        $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        if ($status >= 200 && $status < 300) {
            return $hop > 0 && $permanent ? $url : null;
        }
        $next = curl_getinfo($request, CURLINFO_REDIRECT_URL);
        if (!in_array($status, [301, 302, 303, 307, 308], true) || !is_string($next) || $next === '') {
            throw new RuntimeException("HTTP $status at $url");
        }

        $from = parse_url($url);
        $to = parse_url($next);
        $samePath = ($to['path'] ?? '/') === ($from['path'] ?? '/');
        $sameSite = ($to['host'] ?? '') === ($from['host'] ?? '');
        $wikiMove = ($from['host'] ?? '') === 'wiki.dxcluster.org' && ($to['host'] ?? '') === 'wiki.dxspider.net';
        $path = $to['path'] ?? '/';
        // Cross-site moves need review except for the existing DXSpider wiki domain move.
        $permanent = $permanent && in_array($status, [301, 308], true)
            && ($sameSite || ($wikiMove && $samePath))
            && $path !== '/' && !preg_match('~/(?:login|signin|sign-in)(?:/|$)~i', $path)
            && !isset($to['query']) && ($originalFragment === null || isset($to['fragment']));
        $url = $next;
    }
    throw new RuntimeException('Too many redirects.');
}

function replacePage(string $page, string $original, string $updated): void
{
    $permissions = fileperms($page);
    if ($permissions === false) {
        throw new RuntimeException('Could not read the homepage permissions.');
    }
    $temporary = tempnam(dirname($page), '.dxspider-');
    if ($temporary === false) {
        throw new RuntimeException('Could not prepare the homepage replacement.');
    }

    try {
        if (dirname($temporary) !== dirname($page)
            || file_put_contents($temporary, $updated) !== strlen($updated)
            || !chmod($temporary, $permissions & 0777)) {
            throw new RuntimeException('Could not write a complete homepage replacement.');
        }
        if (file_get_contents($page) !== $original) {
            throw new RuntimeException('The homepage changed during the check. Run again.');
        }
        if (!rename($temporary, $page)) {
            throw new RuntimeException('Could not replace the homepage.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function readHomepage(string $page): array
{
    $original = file_get_contents($page);
    if ($original === false) {
        throw new RuntimeException("Could not read $page.");
    }
    return [$original, Dom\HTMLDocument::createFromString($original)];
}

function updateVersion(Dom\HTMLDocument $document, ?array $latest): ?string
{
    $badge = $document->getElementById('mojo-version');
    if ($badge === null) {
        throw new RuntimeException('Could not identify the homepage version badge.');
    }

    $release = $document->getElementById('mojo-release');
    $build = $document->getElementById('mojo-build');
    $oldVersion = trim($badge->textContent);
    if ($release === null && $build === null
        && preg_match('/\AMojo · v\d+\.\d+(?:\.\d+)? build \d+\z/u', $oldVersion)) {
        // Existing English pages may still use the original single text badge.
        if ($latest !== null) {
            $badge->textContent = "Mojo · {$latest[0]} build {$latest[1]}";
        }
    } elseif ($release !== null && $build !== null
        && $badge->contains($release) && $badge->contains($build)
        && preg_match('/\Av\d+\.\d+(?:\.\d+)?\z/', $release->textContent)
        && preg_match('/\A[0-9]+\z/', $build->textContent)) {
        if ($latest !== null) {
            $release->textContent = $latest[0];
            $build->textContent = $latest[1];
        }
    } else {
        throw new RuntimeException('Invalid homepage version badge.');
    }

    $newVersion = trim($badge->textContent);
    return $newVersion === $oldVersion ? null : "Version $oldVersion → $newVersion";
}

function updateHomepages(string $page, string $state, bool $dryRun): int
{
    $pages = [$page => readHomepage($page)];
    foreach ($pages[$page][1]->querySelectorAll('a[data-language-page][href]') as $choice) {
        $href = $choice->getAttribute('href');
        if ($href === './') {
            continue;
        }
        if (!preg_match('/\A[a-z]{2,3}(?:-[a-z]{2,8})?\.html\z/', $href)) {
            throw new RuntimeException("Invalid language page path: $href");
        }
        $path = dirname($page) . '/' . $href;
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException("Missing language page: $path.");
        }
        $pages[$path] ??= readHomepage($path);
    }

    $latest = null;
    $issues = [];
    try {
        $latest = readMojoVersion($state . '/mojo.git');
        if ($dryRun) {
            echo "GitHub version: Mojo · {$latest[0]} build {$latest[1]}\n";
        }
    } catch (RuntimeException $error) {
        $issues[] = 'Version check: ' . $error->getMessage();
    }

    $checked = [];
    $updates = [];
    foreach ($pages as $path => [$original, $document]) {
        $changes = [];
        $versionChange = updateVersion($document, $latest);
        if ($versionChange !== null) {
            $changes[] = $versionChange;
        }

        foreach ($document->querySelectorAll('a[href]:not([data-language-page])') as $link) {
            $href = $link->getAttribute('href');
            if (str_starts_with($href, '#')) {
                if ($href !== '#' && $document->getElementById(rawurldecode(substr($href, 1))) === null) {
                    $issues[] = basename($path) . ": broken page anchor $href";
                }
                continue;
            }

            if (preg_match('/\A[a-z][a-z0-9-]*\.html\z/', $href)) {
                if (!is_file(dirname($path) . '/' . $href)) {
                    $issues[] = basename($path) . ": missing local page $href";
                }
                continue;
            }

            if (!array_key_exists($href, $checked)) {
                try {
                    $checked[$href] = checkLink($href);
                } catch (RuntimeException $error) {
                    $checked[$href] = null;
                    $issues[] = "$href: " . $error->getMessage();
                }
            }
            if ($checked[$href] !== null) {
                $link->setAttribute('href', $checked[$href]);
                $changes[] = "Link $href → {$checked[$href]}";
            }
        }
        if ($changes !== []) {
            $updates[$path] = [$original, $document->saveHtml() . "\n", array_unique($changes)];
        }
    }

    foreach ($updates as $path => [$original, $updated, $changes]) {
        if (!$dryRun) {
            replacePage($path, $original, $updated);
        }
        foreach ($changes as $change) {
            echo ($dryRun ? 'Would update ' : 'Updated ') . basename($path) . ": $change\n";
        }
    }
    if ($dryRun && $updates === []) {
        echo "No homepage changes proposed.\n";
    }

    foreach (array_unique($issues) as $issue) {
        fwrite(STDERR, "$issue\n");
    }
    if ($dryRun) {
        echo count($pages) . ' pages and ' . count($checked) . " unique external links checked.\n";
    }
    return $issues === [] ? 0 : 1;
}

function requireUpdaterRuntime(): void
{
    if (PHP_VERSION_ID < 80400 || !class_exists(Dom\HTMLDocument::class)
        || !extension_loaded('curl') || !function_exists('proc_open')) {
        throw new RuntimeException('PHP 8.4 CLI with DOM, cURL and proc_open is required.');
    }
}

function insideDirectory(string $path, string $directory): bool
{
    return $path === $directory || str_starts_with($path, rtrim($directory, '/') . '/');
}

function findWebsiteCheckout(): ?string
{
    foreach ([__DIR__, realpath('DXSpiderWeb')] as $candidate) {
        if ($candidate !== false && file_exists($candidate . '/.git')) {
            return $candidate;
        }
    }
    return null;
}

function isDeploymentWebRoot(string $web, ?string $checkout, ?string $tree = null): bool
{
    if ($checkout === null) {
        return true;
    }
    if (insideDirectory($checkout, $web) || insideDirectory($web, $checkout . '/.git')) {
        return false;
    }
    if (!insideDirectory($web, $checkout)) {
        return true;
    }

    $relative = substr($web, strlen($checkout) + 1);
    $command = $tree === null ? ['ls-files', '--', $relative . '/'] : ['ls-tree', $tree, '--', $relative];
    return git('-C', $checkout, '--literal-pathspecs', ...$command) === '';
}

function vhostPaths(string $webDirectory, ?string $checkout): array
{
    $parent = getcwd();
    $web = realpath($webDirectory);
    if ($parent === false || $web === false || !is_dir($web) || dirname($web) !== $parent) {
        throw new RuntimeException("Web directory '$webDirectory' must exist directly below the current directory.");
    }
    if (!isDeploymentWebRoot($web, $checkout)) {
        throw new RuntimeException("Web directory '$webDirectory' overlaps Git metadata or tracked source files.");
    }

    $state = $parent . '/.dxspider-state';
    if (is_link($state)) {
        throw new RuntimeException('The default .dxspider-state must be a directory inside the vhost.');
    }
    return [$web, $state];
}

function websiteCliOptions(array $args, string $script, ?string $checkout, ?string $entryPage = null): array
{
    $dryRun = false;
    $webDirectory = null;
    $paths = [];
    $target = $entryPage === null ? 'path/to/web-root' : 'path/to/index.html';
    $usage = "Usage: php $script [--dry-run] [--web-root DIRECTORY | $target path/to/private-state]";

    while ($args !== []) {
        $arg = array_shift($args);
        if ($arg === '--dry-run') {
            $dryRun = true;
        } elseif ($arg === '--web-root' || str_starts_with($arg, '--web-root=')) {
            $directory = $arg === '--web-root' ? array_shift($args) : substr($arg, strlen('--web-root='));
            if ($webDirectory !== null || $directory === null || $directory === '' || str_starts_with($directory, '--')) {
                throw new InvalidArgumentException($usage);
            }
            $webDirectory = $directory;
        } elseif (str_starts_with($arg, '--')) {
            throw new InvalidArgumentException($usage);
        } else {
            $paths[] = $arg;
        }
    }

    if (count($paths) === 2 && $webDirectory === null) {
        return [$dryRun, ...$paths];
    }
    if ($paths !== []) {
        throw new InvalidArgumentException($usage);
    }
    [$web, $state] = vhostPaths($webDirectory ?? 'public_html', $checkout);
    return [$dryRun, $entryPage === null ? $web : $web . '/' . $entryPage, $state];
}

function updaterStateDirectory(string $path): string
{
    if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
        throw new RuntimeException('Could not create the private state directory.');
    }
    $state = realpath($path);
    if ($state === false || !is_writable($state)) {
        throw new RuntimeException('Could not access the private state directory.');
    }
    return $state;
}

/** @return resource|null */
function acquireUpdaterLock(string $state)
{
    $lock = fopen($state . '/update.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Could not open the updater lock.');
    }
    if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
        return $lock;
    }

    fclose($lock);
    if ($wouldBlock) {
        return null;
    }
    throw new RuntimeException('Could not acquire the updater lock.');
}

function runUpdater(array $args): int
{
    requireUpdaterRuntime();
    [$dryRun, $pageArgument, $stateArgument] = websiteCliOptions(
        $args, 'update-dxspider.php', findWebsiteCheckout(), 'index.html',
    );
    $page = realpath($pageArgument);
    if ($page === false || !is_file($page) || is_link($pageArgument)) {
        throw new RuntimeException('The homepage must be an existing regular file.');
    }

    $state = updaterStateDirectory($stateArgument);
    $lock = acquireUpdaterLock($state);
    if ($lock === null) {
        return 0;
    }

    try {
        return updateHomepages($page, $state, $dryRun);
    } finally {
        fclose($lock);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        exit(runUpdater(array_slice($argv, 1)));
    } catch (Throwable $error) {
        fwrite(STDERR, 'DXSpider updater: ' . $error->getMessage() . "\n");
        exit(2);
    }
}
