<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function requireUpdaterRuntime(): void
{
    if (PHP_VERSION_ID < 80400 || !class_exists(Dom\HTMLDocument::class)
        || !extension_loaded('curl') || !function_exists('proc_open')) {
        throw new RuntimeException('PHP 8.4 CLI with DOM, cURL and proc_open is required.');
    }
}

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

function replacePage(string $page, string $original, string $updated): void
{
    $permissions = fileperms($page);
    if ($permissions === false) {
        throw new RuntimeException('Could not read the page permissions.');
    }
    $temporary = tempnam(dirname($page), '.dxspider-');
    if ($temporary === false) {
        throw new RuntimeException('Could not prepare the page replacement.');
    }

    try {
        if (dirname($temporary) !== dirname($page)
            || file_put_contents($temporary, $updated) !== strlen($updated)
            || !chmod($temporary, $permissions & 0777)) {
            throw new RuntimeException('Could not write a complete page replacement.');
        }
        if (file_get_contents($page) !== $original) {
            throw new RuntimeException('The page changed during the check. Run again.');
        }
        if (!rename($temporary, $page)) {
            throw new RuntimeException('Could not replace the page.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}
