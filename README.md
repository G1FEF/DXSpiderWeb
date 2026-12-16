# DXSpider website

The DXSpider homepage has sixteen language versions. English is the default at `/`, and the language selector links to the other fifteen static homepages. The selector is sorted by English language name and displays each language’s native name.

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

For an existing checkout, run `git -C DXSpiderWeb pull --ff-only` once to pick up the latest deployment script. The deployment script then fetches updates itself. A preview lists the retired Arabic, Indonesian, and Urdu pages that a confirmed deployment will remove. If the checkout has local changes to tracked files, the script lists them and stages the fetched upstream commit while preserving your local changes. A clean checkout is fast-forwarded before staging. The script runs the updater from the staged commit on all sixteen homepages and shows a diff and an rsync preview.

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

## Collect network activity every 15 minutes

The [Network Activity page](https://www.dxspider.net/network-activity.html) reads a public JSON snapshot. The collector uses PHP **8.4 CLI** with PDO SQLite and needs an outbound TCP connection to the configured DXSpider user ports. Deploy the website files first, then run these commands from the vhost directory, one level above the web root.

```sh
php DXSpiderWeb/network-collector.php --dry-run
php DXSpiderWeb/network-collector.php
```

Use `php network-collector.php` if the vhost directory itself is the checkout. If the vhost serves a folder other than `public_html/`, pass the same `--web-root DIRECTORY` as for deployment. The dry run prints the snapshot without writing public data or SQLite history. A successful collection publishes `network-activity.json` in the web root and keeps the database at `.dxspider-state/network.sqlite`. The deployment script preserves the generated snapshot.

The collector keeps the last known software type, identification source and version for each callsign in SQLite. The software chart counts each retained node once, and the build chart covers nodes identified as DXSpider. The type, release and build each expire after `retention_days` (30 by default) from their last report. A route alone cannot renew a build. A software change clears any version from the previous family. Node status, observer coverage and user counts still use the current poll and their existing freshness rules.

The first regular poll after upgrading creates the software history table automatically. It imports available software details from the previous public snapshot if its timestamp matches the latest stored poll and falls within the retention period. Earlier reports cannot be recovered from the old database. A dry run uses an empty in-memory database, so it shows only the newly collected data.

The shipped [configuration](network-config.php) starts with G1FEF-2 at `dxc.hamserve.uk:7300`, using the dedicated read-only login `G1FEF-89`. To add redundant observers or direct checks, copy the configuration into the private state directory and edit that copy:

```sh
install -d -m 0700 .dxspider-state
cp -n DXSpiderWeb/network-config.php .dxspider-state/network-config.php
```

Key each `observers` or `direct_checks` entry by the DXSpider node's expected callsign. Give each endpoint a `host` and optional `port` and `login`. Use a dedicated user login that receives an English routing table, and choose observers with different peer links for better coverage. Optional `direct_checks` are attempted for configured endpoints when a responding observer lacks the route. Add `'collect_version' => true` to a direct check to also query a visible node whose version is missing. Add `'collect_users' => true` to a direct check to also query a visible node whose user count is missing. A successful direct check verifies the responding DXSpider callsign and version. The collector polls each observer independently and compares the views of only those that answered.

| Status | Evidence |
| --- | --- |
| Visible | Every responding observer reported the node in its routing table. |
| Missing route | A responding observer omitted it, while another observer, a direct peer link, or a successful direct check saw it. |
| Not seen | The responding observers omitted it and its reachability is unknown. |
| Endpoint unreachable | No responding observer reported the route and the configured direct port failed to connect. This is a measurement from the collector. |

For a remote node, the collector uses the newest PC92K user count received by a responding observer within the last two hours. The UTC timestamp under the count shows when that observer received it. An observer's own local count takes precedence for its row when available. The collector can also use routing-table counts or configured direct checks as fallbacks. A reported zero is displayed as zero. A dash means no count was available.

The software column uses direct peer types, verified DXSpider versions from observer and direct sessions, and reported software from observers configured with `'collect_node_versions' => true`. Use the read-only node-side command below, or an existing observer login already permitted to run `show/node`. Remote software details can be missing or based on the observer’s last report. Direct link uptime and RTT measure an observer's own link. The public snapshot includes node callsigns and aggregate counts. User callsigns, endpoint addresses, login callsigns, and the SQLite database stay private. If all observers fail, the collector retains the previous public snapshot, which the page marks stale after 15 minutes.

For peers that advertise a DXSpider compatibility identity or omit their software type, the collector also checks a small [reference list](network-software-reference.php) keyed by exact callsign. To identify additional nodes or correct an entry, set `'software_overrides' => ['N2WQ-2' => 'GOCL']` in the private network configuration. Use `null` to ignore a bundled entry and fall back to live observations for that callsign. Supported codes are `DXSP`, `AR-C`, `CCCL`, `GOCL`, `PYCL`, `CLX`, `DXNT`, and `AK1A`. The snapshot's `software_source` field records whether the classification came from a verified session, private configuration, a direct peer type, an observer report, a reference entry, or a compatibility hint. Reference entries only classify nodes already in the collector's observations.

Add this entry to the vhost account's crontab. For a custom web root like `https/`, append `--web-root https`.

```cron
*/15 * * * * cd "$HOME/dxspider.net" && php DXSpiderWeb/network-collector.php
```

Adjust the directory and PHP CLI as in the updater example. The collector shares the deployer's lock and skips overlapping runs.

Network Activity and the footer policy pages use the same sixteen languages as the homepage. The language picker saves the selected language in the first-party `dxspider_lang` cookie. To regenerate localized pages after editing the templates or translation strings, run `python3 translations/build.py`.

The build generates `sitemap.xml` with all canonical HTML URLs and `robots.txt` pointing to it. Submit the live sitemap URL in Google Search Console after deploying. Language links open the selected URL directly.

Deployment uses the existing network snapshot to populate timestamped HTML summaries on the Network Activity and DX Cluster Software pages. After a successful network poll, the collector refreshes those summaries in all sixteen languages.

### Collect versions and advertised user counts from a DXSpider observer

Install or replace the optional read-only [`show/webnodes` command](dxspider/local_cmd/show/webnodes.pl) on an observer you administer. It returns node callsigns, software and build details, and the latest advertised user counts with their receipt times when the observer has them.

1. On the DXSpider host, install the supplied file as `/spider/local_cmd/show/webnodes.pl`, substituting your DXSpider installation path if needed. If DXSpider still serves the old command after replacement, run `load/cmd_cache` from the node's sysop console and retry.
2. Add the collector's callsign to `/spider/local/DXVars.pm` in its `main` package, before the module's final true value. For the default collector:

   ```perl
   our @webnodes_collectors = qw(G1FEF-89);
   ```

   Apply the DXVars change using your normal DXSpider restart procedure. The list scopes access to the collector login without granting it sysop privileges.

3. In the website's private `.dxspider-state/network-config.php`, set `'collect_node_versions' => true` on that observer. For example:

   ```php
   'G1FEF-2' => [
       'host' => 'dxc.hamserve.uk',
       'port' => 7300,
       'collect_node_versions' => true,
   ],
   ```

4. Run `show/webnodes` as the collector login to check the installation. The `DXSPIDER-NODE-USERS 1` section follows the software section. Each data row contains the node callsign, advertised count, and Unix receipt timestamp. Then run the collector again from the vhost directory, for example `php network-collector.php --web-root https` if that is your public directory.

The user-count section reports one of four states:

| Status | Meaning |
| --- | --- |
| `READY` | The observer has received advertised counts, listed below the status. |
| `WAITING` | Metrics collection is active and no counts are cached for known nodes. The observer fills the cache as keepalives arrive, normally about once an hour per advertising DXSpider node. The cache starts empty after a restart. |
| `DISABLED` | DXSpider reports metrics collection is disabled. In DXWeb Admin, open **System → Metrics collection**, tick **Enable historical metrics collection**, and select **Save**. If the status stays disabled, verify that the DXSpider process can read `/spider/local_data/dxweb-metrics-policy.json` and that it contains `{"enabled":true}`. |
| `UNSUPPORTED` | The observer build lacks `DXHealth::pc92k_advertised_get`. |

If the command only displays software rows, check the installed copy and clear the command cache as in step 1. Older observers and older copies of `show/webnodes` continue to supply versions through the existing protocol. The same `collect_node_versions` setting enables both sources when the updated command is present.

## Show live DX spots

The [Live DX spots page](https://www.dxspider.net/live-spots.html) offers the latest 10, 25, 50, or 100 spots. A single server-side relay connects to DXWeb over its authenticated `/ws` WebSocket. It asks for `show/dx 100` over that connection at sign-in to seed the list, then pushes incoming spots to visitors via Server-Sent Events. The list stays visible if the relay loses its upstream connection, with the last update marked stale.

### On the DXSpider node

1. Run the **DXWeb** service from the Mojo tree. On a systemd installation that needs setup, run `cd /spider && sudo perl dxweb/dxweb-menu.pl`, choose **DXWeb**, and review the **Plan / install / update** options. Use the [DXWeb installation guide](https://github.com/EA3CV/dxspider/blob/83bb14958536748a81ba22bb205536ab761250d1/INSTALL_DXWEB.en) for the service and proxy configuration.
2. Keep the DXSpider internal IntMsg listener on loopback, normally `127.0.0.1:27754`. Configure DXWeb to use that listener. Make the DXWeb `/ws` endpoint reachable from the website relay. For HTTPS, forward WebSocket upgrades and preserve the public `Host` and HTTPS scheme at the reverse proxy. For an HTTP service on a private LAN, use its private IP address directly.
3. Use a dedicated ordinary DXSpider user for the relay, separate from your operator and network collector logins. If needed, create it from the local sysop console with `create/user G1FEF-98`, then set a password with `set/password G1FEF-98 <password>`. Use a callsign and SSID allowed by your node's connection policy. Sysop privilege and spot-posting registration are unnecessary.
4. A headless relay cannot complete the public site's Turnstile challenge. If your public DXWeb requires Turnstile, use a separate private DXWeb listener reachable only by the relay, for example behind a VPN or an IP allowlist. Keep the public site's existing settings.

No custom DXSpider command file is required for the spots feed. You can check DXWeb connectivity to the node using the service's `/healthz` endpoint.

The Mojo installer normally exposes DXWeb on port **7380**, including its HTTPS modes. Port **443** is used only if your own HTTPS listener serves DXWeb there. If the relay reports `ECONNREFUSED`, check the listeners on the DXSpider host:

```sh
systemctl status dxweb.service --no-pager
sudo ss -ltnp '( sport = :443 or sport = :7380 or sport = :7480 )'
```

From the website vhost, test the listener before starting the relay. For HTTPS:

```sh
curl --fail --show-error --connect-timeout 5 https://YOUR-DXWEB-HOST:7380/healthz
```

Use the same hostname and port with `wss://` and `/ws` in the relay configuration. For DXWeb listening on plain HTTP at a private IP, test the HTTP health endpoint and use the same IP and port with `ws://`, for example `ws://10.0.0.10:7380/ws`. The relay accepts plain WebSockets on loopback, RFC 1918 IPv4 addresses, and unique-local IPv6 addresses. Use `wss://` for other endpoints.

If the HTTPS check returns `wrong version number`, test `http://YOUR-DXWEB-HOST:7380/healthz`. A successful HTTP response confirms that the listener uses plain HTTP. A loopback tunnel is also supported when direct LAN access is unavailable:

```sh
ssh -N -o ExitOnForwardFailure=yes -L 127.0.0.1:17380:YOUR-DXWEB-HOST:7380 SSH_USER@YOUR-DXWEB-HOST
```

Keep the tunnel running and check `curl -fsS --connect-timeout 5 http://127.0.0.1:17380/healthz` from a second shell. Then set `websocket_url` to `ws://127.0.0.1:17380/ws` and restart the relay. Keep the SSH tunnel running alongside the relay for this configuration.

### On the website vhost

Install Node.js 22 or later and npm for the relay. Deploy the website and install the pinned Node dependency from the checkout with `npm --prefix DXSpiderWeb ci --omit=dev`. Use `npm ci --omit=dev` if the vhost directory is the checkout. Set `live_spots` in the private `.dxspider-state/network-config.php`:

```php
'live_spots' => [
    'callsign' => 'G1FEF-2',
    'title' => 'My DX Cluster',
    'websocket_url' => 'wss://YOUR-DXWEB-HOST:7380/ws',
    'login' => 'G1FEF-98',
    'password' => 'YOUR-DXSPIDER-USER-PASSWORD',
],
```

The optional `title` is public and appears before the source callsign on the Live Spots page. Leave it blank to show just the callsign. Keep the config readable only by the vhost account. From the directory above the public web root, run the relay as that account:

```sh
flock -n .dxspider-state/live-spots-worker.lock node DXSpiderWeb/live-spots-relay.mjs
```

If DXWeb reports a different node callsign, check that `live_spots.callsign` is the server's node callsign and `websocket_url` reaches that node. The `/healthz` response includes `node_call` when available. If DXWeb omits it, the relay checks the local-node heading from `show/users` after login and waits for that check before publishing spots.

The relay is a long-running process. Use your host's process supervisor to keep it running. On a vhost without a supervisor, a Linux user crontab can start it when absent. Stop any foreground test first:

```cron
* * * * * cd "$HOME/dxspider.net" && flock -n .dxspider-state/live-spots-worker.lock node DXSpiderWeb/live-spots-relay.mjs >> .dxspider-state/live-spots-relay.log 2>&1
```

For a checkout in the vhost directory, omit the `DXSpiderWeb/` prefix. If Node is installed under your home directory, put its absolute path in the cron entry. Restart the running relay after changes to its code or configuration. The PHP web process must run as the vhost account to read the relay's private Unix socket. For a custom state path, set `DXSPIDER_STATE_DIRECTORY` in both the relay and PHP web environments. Configure any proxy in front of PHP to stream `live-spots-stream.php` without response buffering.

#### Install Node.js as the vhost user

If `flock` reports `failed to execute node`, check `command -v node`. If the host provides Node.js 22 or later, use its executable path. Otherwise, install it in your home directory with [nvm](https://github.com/nvm-sh/nvm#git-install):

```sh
export NVM_DIR="${NVM_DIR:-$HOME/.nvm}"
if [ ! -s "$NVM_DIR/nvm.sh" ]; then
    git clone --depth 1 --branch v0.42.0 https://github.com/nvm-sh/nvm.git "$NVM_DIR"
fi
. "$NVM_DIR/nvm.sh"
nvm install 22
node --version
command -v node
```

From the vhost directory, run `npm --prefix DXSpiderWeb ci --omit=dev` and start the relay as shown above. Use the path printed by `command -v node` in the cron command, since cron typically does not load your interactive shell configuration.

#### Check the public spot stream

Test the stream independently of the page:

```sh
curl -iN --max-time 5 https://www.dxspider.net/live-spots-stream.php
```

A working request returns HTTP 200 with `Content-Type: text/event-stream` and a `snapshot` event. The test can time out after five seconds because the stream stays open. If Apache returns HTTP 403, start with that request's entry in the vhost error log. Confirm the stream file is deployed in the HTTPS document root, that the Apache and PHP-FPM accounts have the required file access, and that this exact endpoint is permitted to execute through the vhost's existing PHP-FPM handler.

If the error log says `client denied by server configuration` and the document-root `<Directory>` denies PHP files, add the following inside that `<Directory>`, immediately after the denying `<FilesMatch>` block. Use the PHP-FPM socket for that vhost:

```apache
<Files "live-spots-stream.php">
    Require method GET
    SetHandler "proxy:unix:/run/php/YOUR-VHOST-FPM.sock|fcgi://localhost/"
</Files>
```

Run `apachectl configtest` before reloading Apache and retest the stream URL.

From the vhost directory, check whether the relay has a snapshot by printing only the node, count, and freshness:

```sh
php -r '$p = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR)["payload"]; printf("%s: %d spots, %s\n", $p["node"], count($p["spots"]), $p["stale"] ? "stale" : "live");' .dxspider-state/live-spots-history.json
```

The relay may stay quiet while it is running. A second launch with `flock -n` can also exit silently if the lock is already held. If the snapshot has spots while the public endpoint returns 403, focus on the vhost's access rule for the stream. If the stream returns 200 with an `unavailable` event, check that PHP-FPM runs as the vhost account and can reach the relay's socket in the same private state directory.

## Configure the About page contact form

The About pages send requests to `contact.php` in the web root. From the vhost directory, install the recipient and sender configuration as the vhost account:

```sh
install -d -m 0700 .dxspider-state
install -m 0600 DXSpiderWeb/contact-config.php .dxspider-state/contact-config.php
```

Edit the private copy to set `to` to the recipient inbox and `from` to a sender that your mail server accepts. Use the same private state path for PHP-FPM if your vhost sets `DXSPIDER_STATE_DIRECTORY`. PHP must be able to use sessions and send mail through the vhost's configured mail transport. Each message includes the visitor's address as `Reply-To`.

If Apache denies PHP by default, allow only this endpoint to handle GET and POST using the vhost's existing PHP-FPM socket:

```apache
<Files "contact.php">
    Require method GET POST
    SetHandler "proxy:unix:/run/php/YOUR-VHOST-FPM.sock|fcgi://localhost/"
</Files>
```

Run `apachectl configtest` before reloading Apache. Open the About page and submit a test message, then check the configured recipient inbox.
