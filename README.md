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

Keep the Git checkout separate from the live web root. Run the following steps as the updater account during a window when the live cron job is idle and is scheduled to stay idle until deployment finishes.

1. Pull into the checkout, copy the public files into a temporary staging directory, and run the updater against the staged English homepage. The updater refreshes the version and checks links for all ten staged pages before anything goes live.

   ```sh
   cd /srv/dxspider/DXSpiderWeb &&
     git pull --ff-only &&
     stage=$(mktemp -d) &&
     rsync -r public/ "$stage/" &&
     /usr/bin/php8.4 update-dxspider.php "$stage/index.html" /srv/dxspider/state
   ```

   For a deployment ZIP, extract its contents into the staging directory in place of the `rsync` copy, then run the same updater command. Resolve any updater errors before publishing.

2. Compare staging with the live site. Review the version badge and any link changes alongside the expected changes from Git. A diff exit status of `1` means the files differ.

   ```sh
   diff -ru /var/www/dxspider/public "$stage"
   ```

   If an old URL can no longer redirect to a working URL already present on the live site, carry that working URL into the affected staged pages and rerun the updater to verify it. Commit the corrected link to `translations/english-base.html` and the generated pages so the next checkout starts with the working URL.

3. Once the staged changes are verified, deploy the staged files. The first command previews the transfer. The second publishes it, putting updated files into place at the end of the transfer.

   ```sh
   rsync -rcni --delay-updates "$stage/" /var/www/dxspider/public/
   rsync -rci --delay-updates "$stage/" /var/www/dxspider/public/
   ```

   Check the English homepage and a translated page in your browser, then remove the temporary staging directory.
