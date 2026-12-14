<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/website-cli.php';

function deploymentCommand(array $command, array $allowedStatuses = [0]): int
{
    $process = proc_open(
        $command,
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException("Could not start {$command[0]}.");
    }
    stream_copy_to_stream($pipes[1], STDOUT);
    fclose($pipes[1]);
    $status = proc_close($process);
    if (!in_array($status, $allowedStatuses, true)) {
        throw new RuntimeException("{$command[0]} exited with status $status.");
    }
    return $status;
}

function removeDeploymentStage(string $stage): void
{
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($stage);
}

/** List only the generated pages for languages retired from the site. */
function retiredLocalizedPages(string $web, string $stagedPublic): array
{
    $pages = [];
    $prefixes = ['', 'network-activity-', 'network-software-', 'live-spots-', 'observer-collaboration-',
        'cookies-', 'privacy-', 'terms-of-use-'];
    foreach (['ar', 'id', 'ur'] as $language) {
        foreach ($prefixes as $prefix) {
            $name = $prefix . $language . '.html';
            $livePage = "$web/$name";
            if ((is_file($livePage) || is_link($livePage)) && !file_exists("$stagedPublic/$name")) {
                $pages[] = $name;
            }
        }
    }
    return $pages;
}

function deployWebsite(array $args): int
{
    requireUpdaterRuntime();
    $checkout = findWebsiteCheckout();
    if ($checkout === null) {
        throw new RuntimeException('The deployment script needs a Git checkout alongside it or in ./DXSpiderWeb.');
    }
    [$dryRun, $webArgument, $stateArgument] = websiteCliOptions($args, 'deploy-dxspider.php', $checkout);
    if (!$dryRun && !stream_isatty(STDIN)) {
        throw new RuntimeException('Run the deployment in a terminal to review and confirm it, or use --dry-run.');
    }
    $web = realpath($webArgument);
    if ($web === false || !is_dir($web) || (!$dryRun && !is_writable($web))) {
        throw new RuntimeException('Use an existing web root that the deployment account can write to.');
    }
    if (!isDeploymentWebRoot($web, $checkout)) {
        throw new RuntimeException('Choose a live web root separate from the Git metadata and tracked source files.');
    }
    $state = updaterStateDirectory($stateArgument);
    if (insideDirectory($state, $web)) {
        throw new RuntimeException('Keep the updater state directory outside the web root.');
    }

    $lock = acquireUpdaterLock($state);
    if ($lock === null) {
        throw new RuntimeException('The updater or another deployment is running. Try again when it finishes.');
    }

    $stage = null;
    try {
        deploymentCommand(['git', '-C', $checkout, 'fetch']);
        $upstream = git('-C', $checkout, 'rev-parse', '@{upstream}');
        if (!isDeploymentWebRoot($web, $checkout, $upstream)) {
            throw new RuntimeException('The upstream branch tracks files in the live web root. Move the checkout before deploying.');
        }
        $revision = $upstream;
        if (git('-C', $checkout, 'status', '--porcelain', '--untracked-files=no') === '') {
            deploymentCommand(['git', '-C', $checkout, 'merge', '--ff-only', $upstream]);
            $revision = git('-C', $checkout, 'rev-parse', 'HEAD');
        } else {
            echo "Local tracked changes kept in place. Staging from the fetched upstream branch.\n";
            deploymentCommand(['git', '-C', $checkout, 'status', '--short', '--untracked-files=no']);
        }
        $commit = git('-C', $checkout, 'rev-parse', '--short', $revision);

        $path = $state . '/deploy-' . bin2hex(random_bytes(8));
        if (!mkdir($path, 0700)) {
            throw new RuntimeException('Could not create the staging directory.');
        }
        $stage = $path;
        $archive = $stage . '/website.tar';
        deploymentCommand([
            'git', '-C', $checkout, 'archive', '--format=tar', '-o', $archive, $revision,
            'public/', 'update-dxspider.php', 'website-cli.php', 'website-summaries.php',
        ]);
        deploymentCommand(['tar', '-xf', $archive, '-C', $stage]);

        $public = $stage . '/public';
        echo "Checking staged website from Git commit $commit.\n";
        // Load the updater from the staged revision in a fresh process. This process owns the lock.
        $check = <<<'PHP'
            try {
                require $argv[1];
                requireUpdaterRuntime();
                $public = $argv[2];
                $state = $argv[3];
                $status = updateHomepages($public . '/index.html', $state, false);
                if ($status === 0) {
                    require dirname($argv[1]) . '/website-summaries.php';
                    publishWebsiteSummaries(
                        $public,
                        readWebsiteSnapshot($argv[4] . '/network-activity.json'),
                    );
                }
                exit($status);
            } catch (Throwable $error) {
                fwrite(STDERR, 'DXSpider updater: ' . $error->getMessage() . "\n");
                exit(1);
            }
            PHP;
        if (deploymentCommand([
            PHP_BINARY, '-r', $check, $stage . '/update-dxspider.php', $public, $state, $web,
        ], [0, 1]) !== 0) {
            throw new RuntimeException('The staged updater reported errors. Resolve them before publishing.');
        }

        echo "\nDifferences between the live and staged site\n";
        deploymentCommand(['diff', '-ru', $web, $public], [0, 1]);

        $transfer = ['-rci', '--delay-updates', $public . '/', rtrim($web, '/') . '/'];
        echo "\nFiles that would be published\n";
        deploymentCommand(['rsync', '--dry-run', ...$transfer]);

        $retiredPages = retiredLocalizedPages($web, $public);
        if ($retiredPages !== []) {
            echo "\nRetired language pages that would be removed\n" . implode("\n", $retiredPages) . "\n";
        }
        if ($dryRun) {
            echo "Preview complete. The live site was not changed.\n";
        } else {
            echo "\nType deploy to publish these files: ";
            if (trim((string) fgets(STDIN)) === 'deploy') {
                deploymentCommand(['rsync', ...$transfer]);
                foreach ($retiredPages as $name) {
                    if (!unlink("$web/$name")) {
                        throw new RuntimeException("Could not remove retired language page $name.");
                    }
                }
                echo "Published Git commit $commit with the staged version and link updates.\n";
            } else {
                echo "Deployment cancelled.\n";
            }
        }

        removeDeploymentStage($stage);
        return 0;
    } catch (Throwable $error) {
        if ($stage !== null && is_dir($stage)) {
            fwrite(STDERR, "Staging files kept at $stage\n");
        }
        throw $error;
    } finally {
        fclose($lock);
    }
}

try {
    exit(deployWebsite(array_slice($argv, 1)));
} catch (Throwable $error) {
    fwrite(STDERR, 'DXSpider deployment: ' . $error->getMessage() . "\n");
    exit(2);
}
