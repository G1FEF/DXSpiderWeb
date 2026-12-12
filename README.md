# DXSpider website

The DXSpider homepage has ten language versions. English is the default at `/`, and the language selector links to the other nine static pages.

## Deploy on a vhost

Sign in as the vhost account and run the commands from the directory **one level above** the configured public web directory. For example, if the host serves `$HOME/dxspider.net/public_html`, start in `$HOME/dxspider.net`. The Git checkout can be the vhost directory itself or a separate `DXSpiderWeb/` directory alongside the web root.

```text
dxspider.net/
├── public_html/       Web root served by the vhost
├── DXSpiderWeb/       Git checkout, deployment script and updater
└── .dxspider-state/   Private Git cache, lock and deployment staging
```

From the vhost directory, clone the repo and preview the deployment:

```sh
git clone https://github.com/G1FEF/DXSpiderWeb.git DXSpiderWeb
php DXSpiderWeb/deploy-dxspider.php --dry-run
```

If the vhost directory itself is already the Git checkout, use the scripts directly:

```sh
git pull --ff-only
php deploy-dxspider.php --dry-run
```

For this layout, use a live directory such as `public_html/` for the vhost document root. The repo's tracked `public/` directory contains the source website files. If the vhost already serves `public/`, use the separate `DXSpiderWeb/` checkout layout above.

Both scripts default to `public_html/` directly below the current directory. They create `.dxspider-state/` in the same directory. The vhost account needs write access to that directory, the Git checkout, and the public web directory. The scripts require PHP **8.4 CLI** with DOM, cURL, and `proc_open()`, plus Git on `PATH` and outbound HTTPS. Deployment also uses tar, diff, and rsync. If `php` points to a different PHP version, use your host's PHP 8.4 CLI command instead.

For a different web directory, pass `--web-root DIRECTORY` to both scripts. For example, if the vhost serves `site/`, run these commands from its parent:

```sh
php DXSpiderWeb/deploy-dxspider.php --dry-run --web-root site
php DXSpiderWeb/update-dxspider.php --dry-run --web-root site
```

Use the same `--web-root` option when publishing and in the cron command. The scripts also accept their original two positional paths if you need to specify a separate state directory.

Use the deployment script to publish the first version and subsequent updates. If you already have the deployment ZIP, you can extract its contents directly into the web root, then run the updater once. Configure the vhost to serve `index.html` as its directory index. For a deployment on another domain, update the canonical, alternate-language, social, and structured-data URLs before publishing.

## Stage and deploy future updates

From the same vhost directory, preview and review the staged changes:

```sh
php DXSpiderWeb/deploy-dxspider.php --dry-run
```

For an existing checkout, run `git -C DXSpiderWeb pull --ff-only` once to pick up the vhost-relative commands. The deployment script then fetches updates itself. If the checkout has local changes to tracked files, the script lists them and stages the fetched upstream commit while preserving your local changes. A clean checkout is fast-forwarded before staging. The script runs the updater on all ten staged pages and shows a diff and an rsync preview.

To publish, run without `--dry-run` from an interactive terminal:

```sh
php DXSpiderWeb/deploy-dxspider.php
```

Review the diff and type `deploy` to publish that staged copy. Check the English homepage and a translated page after deployment. The deployment script holds the same lock as the cron updater, so an overlapping cron run skips that check.

If the staged updater reports an error, the script stops before publishing and prints the staging directory for diagnosis. If an old URL can no longer redirect to a working URL that cron previously wrote to the live site, update the link in `translations/english-base.html` and the generated pages, commit the fix to the deployment branch, and rerun the script.

## Run the PHP updater from cron

After publishing, test the updater from the vhost directory:

```sh
php DXSpiderWeb/update-dxspider.php --dry-run
```

It finds the English `index.html` and the nine translated pages. It refreshes each Mojo version badge, checks links, and rewrites verified permanent HTTPS redirects on approved hosts. It reports broken links for review. The build 940 release notes and console example remain historical snapshots.

Run `crontab -e` as the vhost account and add the following entry, replacing `$HOME/dxspider.net` with the directory above your web root. It runs daily at 04:15 in cron's local timezone.

```cron
PATH=/usr/local/bin:/usr/bin:/bin
15 4 * * * cd "$HOME/dxspider.net" && php DXSpiderWeb/update-dxspider.php
```

If the vhost directory is itself the checkout, use `php update-dxspider.php` after the `cd` in the cron entry. If you use explicit paths, pass the same private state directory to the deployment script and the cron updater so they share a lock. A run with no changes or issues is quiet. The updater exits with status `1` for version or link-check issues and `2` for usage or fatal errors.
