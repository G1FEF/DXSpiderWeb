# DXSpider website

The DXSpider homepage has ten language versions. English is the default at `/`, and the language selector links to the other nine static pages.

## Deploy the website

1. Check out the repository on the server. This example uses `/srv/dxspider/DXSpiderWeb` for the checkout and `/var/www/dxspider/public` for the web root. Adjust the paths to suit your host.

   ```sh
   git clone https://github.com/G1FEF/DXSpiderWeb.git /srv/dxspider/DXSpiderWeb
   ```

2. Configure the HTTPS virtual host for `www.dxspider.net` to serve `/var/www/dxspider/public`, with `index.html` as the directory index. Deploy the **contents** of `public/`, keeping the HTML files, `style.css`, and the `flags/` directory together.

   ```sh
   mkdir -p /var/www/dxspider/public
   rsync -r /srv/dxspider/DXSpiderWeb/public/ /var/www/dxspider/public/
   ```

   If you already have the deployment ZIP, you can extract it directly into the same web root. Keep the Git checkout, `translations/`, the PHP updater, and its state directory outside the web root. For a deployment on another domain, update the canonical, alternate-language, social, and structured-data URLs before publishing.

3. Confirm that `/` loads in English and that the language selector opens a translated page with its stylesheet and flags. For example, check `/es.html` and `/ar.html` in your browser.

## Run the PHP updater

The updater needs PHP **8.4 CLI** with DOM, cURL, and `proc_open()`, plus Git on `PATH` and outbound HTTPS access. Run it as an account that can write to the deployed HTML files and their parent directory. The script replaces each changed file atomically.

Create a private state directory owned by the account that will run the updater. Run these commands as that account. The parent directory must already be writable by it.

```sh
install -d -m 0700 /srv/dxspider/state
/usr/bin/php8.4 /srv/dxspider/DXSpiderWeb/update-dxspider.php --dry-run /var/www/dxspider/public/index.html /srv/dxspider/state
```

Use the path to your PHP 8.4 CLI binary if it differs from `/usr/bin/php8.4`. The dry run fetches the Mojo version from the GitHub mirror, checks the links, and reports proposed changes without writing the HTML. It uses the state directory for its Git cache and lock.

Pass the deployed English `index.html` as the entry point. The updater discovers the nine translated pages from its language selector, so all ten HTML files must be present. It updates each page's Mojo version badge and rewrites verified permanent HTTPS redirects on approved hosts. Broken links are reported for review. The build 940 release notes and console example are historical snapshots.

### Schedule with crontab

Run `crontab -e` as the same account and add the following entry. It runs daily at 04:15 in cron's local timezone.

```cron
PATH=/usr/local/bin:/usr/bin:/bin
15 4 * * * /usr/bin/php8.4 /srv/dxspider/DXSpiderWeb/update-dxspider.php /var/www/dxspider/public/index.html /srv/dxspider/state
```

Check cron's output for updates and link errors. If your server has cron mail configured, cron can deliver that output by email. The script exits with status `1` for version or link-check issues and `2` for usage or fatal errors. A run with no changes or issues is quiet.

## Stage and deploy future updates

Run `deploy-dxspider.php` from the server checkout as the updater account. It uses the same PHP 8.4 CLI and shared state directory as cron, and needs Git, tar, diff, and rsync on `PATH`. The script holds the updater's lock until it finishes, so an overlapping cron run skips that check. The existing crontab command stays the same.

If the checkout predates the deployment script, run `git pull --ff-only` from the checkout once to get it. After that, the script pulls the configured branch with a fast-forward only, stages the tracked `public/` files in the private state directory, and runs the updater against all ten staged pages.

Preview the deployment:

```sh
/usr/bin/php8.4 /srv/dxspider/DXSpiderWeb/deploy-dxspider.php --dry-run /var/www/dxspider/public /srv/dxspider/state
```

The preview updates the Git checkout and runs the updater on the staging copy. It shows the diff against the web root and the files rsync would transfer. Check that the Mojo badge and working links agree with what you expect to publish.

To publish, run without `--dry-run` from an interactive terminal:

```sh
/usr/bin/php8.4 /srv/dxspider/DXSpiderWeb/deploy-dxspider.php /var/www/dxspider/public /srv/dxspider/state
```

Review the diff and type `deploy` to publish that same staged copy. Rsync puts updated files into place at the end of the transfer. Check the English homepage and a translated page after deployment.

If the staged updater reports an error, the script stops before publishing and prints the path to the preserved staging files for diagnosis. An older URL may stop redirecting to a working URL that cron previously wrote to the live site. In that case, update the link in `translations/english-base.html` and its generated pages, commit the fix to the deployment branch, and rerun the script. The diff also lets you catch an old URL that now returns a different page.
