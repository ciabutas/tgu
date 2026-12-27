# Project State — TG Uploader

Last updated: **2026-12-20**

This file is a rebuild/operations cheat sheet. It intentionally contains **no real
credentials**. Secrets live only in:

- `/home/tgapp/.tgapp/.env` — runtime configuration and Telegram credentials
- `/home/tgapp/.tgapp/SECRETS.txt` — generated web password and API token

> If this file is inside the web root, do not add tokens, password hashes, API hashes, bot
> tokens, or private channel IDs to it.

## 1. What this project is

A self-hosted Telegram uploader using **MadelineProto with a shared bot token** for all
uploads (MTProto, so it bypasses the Bot API's 50 MB limit and can send files up to the
MTProto bot ceiling of **2 GB**). Telegram users may sign in with their own phone/code/2FA
solely to discover channels where they are admins; uploads still use the shared bot.

Input paths:

- media sent or forwarded to the bot
- direct HTTP(S) URL
- any page supported by `yt-dlp` (YouTube, Vimeo, TikTok, X, and many other sites)
- browser chunked upload
- watched local folders

Output:

- media sent to one or more Telegram channels/groups with `sendVideo`, `sendDocument`, or `sendGif`
- Bot API `file_id` and `file_unique_id` stored in SQLite and returned by the API
- web panel with password login, live queue, and channel-title picker
- Bearer-token HTTP API for automation

## 2. Current deployment snapshot

| Item | Value |
| --- | --- |
| Public URL | `https://tg.example.com/` (root; a `/tg` subpath is also supported) |
| Source repositories | Gitea mirror (`http://GITEA-HOST:3000/OWNER/tg-uploader`) and GitHub `ciabutas/tgu` |
| Project root | `/opt/tg-uploader` (example) |
| Runtime root | `/home/tgapp/.tgapp` (`0700`, outside docroot) |
| Host deployment | nginx + PHP-FPM and a user systemd unit (`tgapp.service`) with `Restart=always`; linger enabled |
| Docker/CasaOS | prebuilt image `ghcr.io/ciabutas/tgu`; `web` + `worker` containers share `/DATA/AppData/tg-uploader/data`; web port `8035` in `deploy/casaos-compose.yml` |
| Image CI | `.github/workflows/docker-image.yml` builds `linux/amd64` + `linux/arm64` and pushes `:latest` and commit tags to GHCR |
| Telegram bot | `@your_bot`; token is in the runtime `.env`. One shared bot performs all uploads. |
| Web PHP | PHP 8.3+ FPM (the host may use 8.4); same application user as the worker on the host |
| CLI PHP | PHP 8.3+ 64-bit |
| yt-dlp | pip `yt-dlp[default,curl-cffi]` (host: user pip `~/.local/bin/yt-dlp`; Docker: venv `/opt/yt-dlp`) |
| Queue at last check | live queue inspected during debugging (stuck reupload jobs `#346/#347` canceled; daemon restarted and healthy) |
| Watcher | disabled (`WATCH_DIRS` empty) |
| Targets | channels where the bot is admin; owner can set `TARGET_CHANNELS`, users refresh their own list at `/channels` |
| Codec defaults | `AUTO_REMUX=true`, `AUTO_TRANSCODE=true` |
| Auth | owner password (`WEB_PASSWORD` / `WEB_PASSWORD_HASH`) + Telegram phone/code/2FA login for users; new users are pending until approved |
| Service | host user unit `~/.config/systemd/user/tgapp.service`, or the Docker `worker` container. Only one worker per bot token. |
| Health at last check | `php bin/check.php` → `0 failure(s), 0 warning(s)` |

The web/FPM pool should run as the same application user as the worker (`tgapp` in the
example above), not `www-data`, so both can read/write the runtime and the per-user Telegram
sessions. On a rebuild, either keep that pool user or grant the web user read access to the
project and write access to the runtime directories.

Multi-user mode: the owner account is user id `0` and authenticates with the password. Other
users authenticate through `/telegram` with their own phone/code/2FA and get a MadelineProto
session under `user-sessions/`. They see only channels where they are admins and where the
shared bot is also an admin. The owner approves users at `/users`; jobs and uploads are
scoped by `user_id`.

In Docker mode there are two containers from the same image: `web` runs nginx + PHP-FPM and
`worker` runs `bin/daemon.php`. Both mount the same data directory (`/data`, or
`/DATA/AppData/tg-uploader/data` on CasaOS), so they share `.env`, SQLite, sessions, and logs.
The worker waits for Telegram credentials and does not build anything locally.

## 3. Architecture / data flow

```text
Browser / API / Telegram bot / CLI / watched folder
                    |
                    v
  Web auth: owner password or Telegram user session
                    |
                    v
 SQLite queue (jobs, uploads, users, user_channels)
                    |
       Worker queue tick every 2 seconds
                    |
                    v
            UploadService
       /          |           \
 SourceResolver  MediaProbe   MadelineProto
 (local/web/url/  (ffprobe,   (sendVideo,
  ytdlp/telegram)   remux,     sendDocument,
                    transcode, sendGif)
                    thumb)
                    |
                    v
        Telegram target channel(s)/group(s)
                    |
                    v
       jobs.file_id + jobs.message_id
```

The daemon is both the Telegram update handler and the queue worker. On the host there is
**no separate worker process**; in Docker the `worker` container runs that daemon and the
`web` container serves the panel/API.

Multi-user scoping happens in the web layer and in `Queue`: the owner (user id `0`) sees all
jobs, while a Telegram user sees only jobs/uploads with their `user_id`. Non-owner jobs are
rejected unless the target is one of their `user_channels` rows with status `ready`, which is
set only after the Bot API confirms the shared bot is an admin of that channel. `/api/v1`
requests are treated as owner-scoped.

## 4. Fast rebuild from zero

### 4.1 Install system packages

Debian/Ubuntu example. Use the PHP version available on the host; the app requires PHP 8.3+
and 64-bit PHP.

```bash
sudo apt update
sudo apt install -y nginx composer ffmpeg sqlite3 curl unzip \
  php8.3-cli php8.3-fpm php8.3-opcache php8.3-sqlite3 php8.3-curl \
  php8.3-mbstring php8.3-xml php8.3-gmp php8.3-zip
```

Required PHP extensions: `pdo_sqlite`, `sqlite3`, `fileinfo`, `mbstring`, `curl`.
`gmp` is recommended.

If the host only has PHP 8.4, replace `8.3` with `8.4` in the package names. Keep the
composer platform constraint in mind: `composer.json` currently pins `8.3.37`.

### 4.2 Install project dependencies

```bash
cd /opt/tg-uploader
composer install --no-dev --optimize-autoloader
```

Do not commit or copy `vendor/` if you are rebuilding from source; regenerate it with
Composer.

### 4.3 Create the runtime outside the web root

Preferred first run: open `/setup` in the browser and complete
the form. It writes `.env` and generates secrets. On a host, `bin/setup.php` is the CLI
fallback:

```bash
php bin/setup.php
chmod 700 /home/tgapp/.tgapp
chmod 600 /home/tgapp/.tgapp/.env /home/tgapp/.tgapp/SECRETS.txt
```

`bin/setup.php` is safe to re-run: it does **not** overwrite an existing `.env` settings,
except that non-empty `API_ID`/`API_HASH`/`BOT_TOKEN` environment variables are synced
into it (values are never printed). In Docker, the same paths live under `/data`, and the
setup wizard writes `/data/.env`. The same three variables may be passed as container
environment variables (empty by default in `docker-compose.yml` and
`deploy/casaos-compose.yml`); non-empty values take precedence over `.env`, are synced
into it by the entrypoint's `bin/setup.php` run, and when all three are present
`telegramConfigured()` is true so the initial Setup wizard is skipped (the dashboard no
longer redirects to `/setup`; `ADMIN_IDS` can still be set there later). Empty container
values never shadow `.env` — `Config::load()` snapshots only non-empty process env vars,
loads `.env` mutably (superglobals only, no `putenv`), then restores the snapshot.

The runtime tree (created by setup and `Config` on first load):

```text
/home/tgapp/.tgapp/
├── .env
├── SECRETS.txt
├── sessions/             # shared bot session (bot.madeline)
├── user-sessions/        # per-user Telegram MTProto sessions
├── db/
├── logs/
├── tmp/
├── chunks/
├── downloads/
└── web-sessions/
```

### 4.4 Fill in `/home/tgapp/.tgapp/.env`

Use `.env.example` as the canonical template. Minimum required values:

```dotenv
API_ID=...
API_HASH=...
BOT_TOKEN=...
ADMIN_IDS=...                   # Telegram USER IDs only (never channel IDs)
DEFAULT_TARGET=-100...          # or @channel; comma-separated for several
TARGET_CHANNELS=-100...,-100... # channels shown in the owner picker
WEB_PASSWORD=                   # optional plaintext login password (wins over the hash)
WEB_PASSWORD_HASH=...
API_TOKEN=...
APP_URL=https://tg.example.com
TGAPP_RUNTIME=/home/tgapp/.tgapp
SESSION_PATH=/home/tgapp/.tgapp/sessions/bot.madeline
USER_SESSION_DIR=/home/tgapp/.tgapp/user-sessions
DB_PATH=/home/tgapp/.tgapp/db/queue.sqlite
MAX_FILE_BYTES=2147483648
YTDLP_BIN=/home/tgapp/.local/bin/yt-dlp
ALLOW_YTDLP=true
ALLOW_TELEGRAM_SIGNUP=true
```

Important: `API_ID`/`API_HASH` identify the MTProto **application**, not a phone account.
The bot token is the only Telegram login used for uploads; `/telegram` creates optional
per-user sessions for channel discovery.

To find your Telegram user ID, start the bot and send `/id`, then put the reported
`sender_id` in `ADMIN_IDS`. `ADMIN_IDS` must contain **user IDs only** — channel IDs do not
grant bot control. `/id` responds for any chat; other commands reply “Not authorized” unless
the sender is in `ADMIN_IDS`.

### 4.5 Install/update yt-dlp (pip, with curl-cffi)

The distro package is often too old. Install from PyPI with the `default` and
`curl-cffi` extras — curl-cffi enables TLS impersonation targets that help with
YouTube bot checks (on top of the cookies file from Setup section 6):

```bash
python3 -m pip install -U "yt-dlp[default,curl-cffi]"
# or, isolated in a venv (same layout the Docker image uses at /opt/yt-dlp):
python3 -m venv ~/.tgapp/yt-dlp-venv
~/.tgapp/yt-dlp-venv/bin/pip install -U "yt-dlp[default,curl-cffi]"
yt-dlp --version   # user pip puts the script in ~/.local/bin
```

The Docker image does exactly this in a venv at `/opt/yt-dlp` (symlinked to
`/usr/local/bin/yt-dlp`), pinned by the `YTDLP_VERSION` build arg
(`yt-dlp[default,curl-cffi]==$YTDLP_VERSION`, or latest when set to `latest`);
bookworm's Python 3.11 satisfies yt-dlp's `>=3.11` and curl-cffi ships
cp310-abi3 manylinux wheels for amd64 + arm64.

Set `YTDLP_BIN` to that path and keep `ALLOW_YTDLP=true`. For age/region/login-restricted
sites, set `YTDLP_COOKIES` to a Netscape-format cookie file. The URL form’s **Auto** mode
tries a direct download first and retries with `yt-dlp` when the response is HTML (or the
direct request fails); choose **Direct file URL** to force a direct download or **yt-dlp** to
force the extractor.

### 4.6 Verify config and bot login

Stop any running daemon first; MadelineProto allows only one process per session.

```bash
pkill -f '^php bin/daemon.php$' || true
php bin/check.php
php bin/login.php
```

`bin/login.php` is optional if the session already exists. If the bot token changes, stop the
daemon, rename/remove `sessions/bot.madeline`, then run `bin/login.php` again.

### 4.7 Install the systemd service

The repository template `deploy/tgapp.service` is a **system** unit for a dedicated `tgapp`
user:

```bash
cd /opt/tg-uploader
sudo cp deploy/tgapp.service /etc/systemd/system/tgapp.service
sudo systemctl daemon-reload
sudo systemctl enable --now tgapp
sudo systemctl status tgapp --no-pager
php bin/check.php
```

A per-user unit works without root. Copy the template to
`~/.config/systemd/user/tgapp.service`, remove `User=`/`Group=`, point
`WorkingDirectory`/`Environment`/`ExecStart` at the current checkout/runtime, then:

```bash
systemctl --user daemon-reload
systemctl --user enable --now tgapp
sudo loginctl enable-linger "$USER"
systemctl --user status tgapp --no-pager
php bin/check.php
```

Do not run the temporary daemon and the systemd service at the same time. The unit uses
`Restart=always`, which is what makes the Setup page’s **Restart worker** button work: the
web app writes `daemon_restart_requested`, the worker exits when it is idle between checks,
and systemd starts it again. A bare unsupervised `php bin/daemon.php` will exit and stay down.

Key unit settings:

- `User=tgapp`, `Group=tgapp` in the system template
- `WorkingDirectory` at the checkout and `TGAPP_RUNTIME` at the runtime directory
- `ExecStart=/usr/bin/php .../bin/daemon.php`
- `ProtectHome=read-only` with `ReadWritePaths=/home/tgapp/.tgapp` in the system template

If you move the runtime directory, update both `TGAPP_RUNTIME` and `ReadWritePaths`.

### 4.8 nginx / PHP-FPM

The app generates path-based routes from `APP_URL`:

```text
https://tg.example.com/
https://tg.example.com/login
https://tg.example.com/api/v1/health
```

A `/tg` subpath works too: set `APP_URL=https://tg.example.com/tg` and the generated links become
`/tg/login`, `/tg/api/v1/health`, and so on. The old `/index.php?r=...` form remains accepted
for compatibility, but it is no longer generated.

Install the snippet that matches the public path, then reload nginx:

```bash
# Root install (APP_URL=https://tg.example.com)
sudo cp deploy/nginx-root.conf /etc/nginx/snippets/tgapp.conf

# Subpath install (APP_URL=https://tg.example.com/tg)
sudo cp deploy/nginx-tg.conf /etc/nginx/snippets/tgapp.conf

# Include inside the tg.example.com server { ... } block:
#   include /etc/nginx/snippets/tgapp.conf;
sudo nginx -t
sudo systemctl reload nginx
```

The snippets also deny direct access to `/bin/`, `/src/`, `/bot/`, `/vendor/`, `/deploy/`,
`/docs/`, and `/docker/` (with a `/tg` prefix in the subpath variant). Keep those denials.

Browser uploads are sent in `WEB_CHUNK_SIZE` chunks (default **1 MiB**). Ensure nginx's
`client_max_body_size` is at least that size; `2m` is safer than the default `1m`. If nginx
returns **413**, lower `WEB_CHUNK_SIZE` (for example `524288`) or raise
`client_max_body_size`.

### 4.9 Smoke tests

```bash
# Unauthenticated health
curl -fsS 'https://tg.example.com/health'

# Authenticated API health
TOKEN=$(awk '/^API token:/ {print $3}' /home/tgapp/.tgapp/SECRETS.txt)
BASE='https://tg.example.com/api/v1'
curl -fsS -H "Authorization: Bearer $TOKEN" "$BASE/health"

# CLI queue test against a private test channel
cd /opt/tg-uploader
php bin/enqueue.php --source /home/tgapp/test.mp4 --target '<chat_id>' --wait
```

### 4.10 Docker / CasaOS deployment (prebuilt GHCR image)

Images are built and pushed by GitHub Actions; **CasaOS must not build locally**:

- `ghcr.io/ciabutas/tgu:latest` plus commit tags
- `linux/amd64` and `linux/arm64`
- workflow: `.github/workflows/docker-image.yml`

Deployment files:

- `deploy/casaos-compose.yml` — `web` + `worker`, shared CasaOS data directory, port `8035`
- `docker-compose.yml` — local/self-hosted Compose equivalent
- `Dockerfile` — multi-stage image (`composer:2` vendor stage + PHP-FPM runtime)
- `docker/nginx.conf` — serves the app at `/`, with path-based and legacy `?r=` routes
- `docker/php.ini` — container PHP defaults
- `docker/supervisord.conf` — web container process manager
- `docker/entrypoint.sh` — runtime bootstrap; worker waits for Telegram credentials
- `.dockerignore` — excludes secrets/runtime/vendor/docs from the build context

CasaOS quick start:

1. Import `deploy/casaos-compose.yml` (or create the two services manually) and set
   `WEB_PASSWORD` in the stack environment. Optionally also fill `API_ID`, `API_HASH`
   and `BOT_TOKEN` (empty by default) in the **web** service only — the web entrypoint
   syncs them into the shared `data/.env` at startup (step 3's wizard is then skipped)
   and the worker reads credentials from that file, so the worker template carries no
   copies (only `PUID`/`PGID`, which both entrypoints need).
2. Pull and recreate from the registry:

```bash
docker compose -f deploy/casaos-compose.yml pull
docker compose -f deploy/casaos-compose.yml up -d
```

3. Open `http://<casaos-ip>:8035/`, log in with the owner password, and complete `/setup`
   (skipped automatically when `API_ID`/`API_HASH`/`BOT_TOKEN` were provided as
   environment variables; then only `ADMIN_IDS`/targets remain, settable via **Setup**).
4. Confirm the worker is online:

```bash
curl -fsS 'http://<casaos-ip>:8035/health'
docker logs --tail=120 tg-uploader-worker
```

Docker notes:

- CasaOS data path: `/DATA/AppData/tg-uploader/data` mounted at `/data`; both containers
  share `.env`, SQLite, the bot session, per-user sessions, and logs.
- `WEB_PASSWORD` is passed as an environment variable and takes precedence over
  `WEB_PASSWORD_HASH`. Without it, read the generated password from `data/SECRETS.txt`.
- `API_ID`/`API_HASH`/`BOT_TOKEN` may likewise be passed as (empty-by-default) environment
  variables — in the CasaOS template on the **web** service only (the worker reads the
  shared `data/.env` that the web entrypoint syncs; plain `docker-compose.yml` passes
  them to both via its anchor, which is harmless). Non-empty values win over
  `data/.env`, are synced into it by the entrypoint, and skip the initial Setup wizard
  when all three are filled.
- App icon: `assets/favicon.svg` (verbatim `currentColor` artwork, used by all web pages)
  and `assets/icon.svg` (same paths with `color="#54a9eb"` baked in for externally loaded
  `<img>` contexts). CasaOS `x-casaos.icon` points at
  `https://cdn.jsdelivr.net/gh/ciabutas/tgu@main/assets/icon.svg`, so it only updates
  after pushing to GitHub (and jsDelivr cache expiry).
- The CasaOS compose template maps web port `8035`; local Compose defaults to `8080`
  (`TGAPP_PORT` overrides it).
- The worker waits for Telegram credentials and does not need a local build. Both
  containers run the idempotent `bin/setup.php` bootstrap (under a flock on every start):
  it creates `.env` when missing and syncs any non-empty credential environment variables.
- The Setup page’s **Restart worker** button writes `daemon_restart_requested`; the worker
  exits when idle and Docker’s restart policy/supervisor brings it back.
- Do not run the host `tgapp` service and the Docker worker at the same time — both would
  use the same bot token/session.
- If a stale bot session causes a crash loop, stop the stack, remove
  `/DATA/AppData/tg-uploader/data/sessions/bot.madeline*`, and start it again so the
  entrypoint/log-in flow recreates it.
- For watched/local files, mount the host folder into both containers (for example
  `/srv/media:/watch:ro`) and set `ALLOWED_LOCAL_ROOTS=/data,/watch`, `WATCH_DIRS=/watch`.
- If the host user cannot access the Docker socket, add them to the `docker` group and
  re-login, or run Compose with `sudo`.

Then verify:

1. Web login at `https://tg.example.com/` (or `http://<casaos-ip>:8035/`).
2. `/setup` saves config and **Restart worker** brings the worker back.
3. Telegram login `/telegram` registers a pending user, who stays signed in on `/profile` with a **Waiting for approval** banner; owner approves it at `/users`.
4. User `/channels` refresh shows bot-admin channels as `ready`.
5. Bot: send `/start`, `/id`, `/target`, then a small video/document.
6. Telegram target channel receives the media; `file_id` appears after `done`.

## 5. Runtime files and what to back up

```text
/home/tgapp/.tgapp/
├── .env                  # credentials/config, 0600
├── SECRETS.txt           # web password + API token, 0600
├── sessions/
│   └── bot.madeline/     # shared MadelineProto bot session (directory)
├── user-sessions/        # per-user MadelineProto sessions (Telegram login)
├── db/
│   ├── queue.sqlite
│   ├── queue.sqlite-wal
│   └── queue.sqlite-shm
├── logs/
│   ├── daemon.log
│   ├── daemon.out
│   ├── bot.log
│   ├── worker.log
│   └── web.log
├── tmp/                  # remux/transcode/thumbnails
├── chunks/               # in-progress browser/API chunks
├── downloads/            # URL/yt-dlp/web assembled files
├── web-sessions/         # PHP session files
└── watch-state.json      # watcher de-duplication state (if watcher used)
```

To migrate safely, stop the daemon first so SQLite WAL is not being written:

```bash
sudo systemctl stop tgapp 2>/dev/null || true
pkill -f '^php bin/daemon.php$' || true
rsync -a /home/tgapp/.tgapp/ /backup/tgapp-runtime/
```

Minimum backup for a rebuild: `.env`, `sessions/`, `user-sessions/`, `db/`,
`watch-state.json` if used, and `yt-dlp-cookies.txt` if uploaded via the wizard.
`SECRETS.txt` is useful until the password/token is stored elsewhere. (yt-dlp itself is
reinstalled with pip — see §4.5 — not backed up.)

The shared bot session is recoverable with `BOT_TOKEN`; no phone login is needed. If you lose
it, run `bin/login.php` again. Per-user sessions can be recreated by signing in again at
`/telegram`.

## 6. Code map

| Path | Purpose |
| --- | --- |
| `index.php` | Web front controller; bootstraps config/database and runs `Web\App` |
| `bot/Bot.php` | MadelineProto event handler, admin commands, 2-second queue cron, watcher, heartbeat, pruning |
| `bot/UploadService.php` | Job processing: target resolution, Telegram re-send, source processing, probe/remux/transcode, upload; refreshes `heartbeat_at` during reupload/download progress |
| `src/Config.php` | `.env` loading, runtime paths, validation helpers, watcher settings |
| `src/Database.php` | SQLite connection, WAL/busy timeout, schema migrations v1–v9 |
| `src/Queue.php` | Job/upload/target queue, claim transaction, retry/cancel (supports force), delete/deleteMany/count, stats, user-scoped job shape |
| `src/Users.php` | Telegram users and `user_channels`; pending/active/suspended and ready/needs_bot states; Google and MetaMask link/unlink (`linkGoogle`/`unlinkGoogle`, `linkMetamask`/`unlinkMetamask`); user export/import (`exportAll`/`importAll`) |
| `src/EthereumSignature.php` | Ethereum address normalization and EIP-191 `personal_sign` verification for MetaMask (`keccak256` + secp256k1 address recovery, pure PHP via the existing phpseclib4 dependency) |
| `bin/export-users.php` / `bin/import-users.php` | CLI user export/import for server migrations (web equivalents on the owner `/users` page) |
| `src/TelegramLogin.php` | Per-user phone/code/2FA login, MadelineProto session storage, admin-channel discovery |
| `src/BotApi.php` | Bot API `getMe`, `getChat`, `getChatMember`; verifies the shared bot is a channel admin |
| `src/TargetRegistry.php` | Resolves channel titles through Bot API `getChat`; fills the owner picker |
| `src/SourceResolver.php` | Resolves local, web, URL, yt-dlp, and Telegram sources |
| `src/MediaProbe.php` | ffprobe metadata, compatibility rules, thumbnail, remux, transcode, MIME detection |
| `src/Util.php` | JSON/HTML escaping, URL validation, SSRF guard, async download, async process runner |
| `src/Web/App.php` | Owner/user auth, `/setup`, `/telegram`, `/google` + `/google/callback`, `/metamask/nonce` + `/metamask/callback`, `/channels` (owner Channels page, or user My channels), `/repost` redirect, `/profile`, `/users`, dashboard, internal web API, `/api/v1`, chunked uploads, restart-worker action |
| `assets/app.js` | Dashboard polling, chunked upload client, URL form, channel picker, cancel/retry, jobs pagination/filter, force-cancel/delete/clear |
| `assets/repost.js` | Channels page: bot-channel list with deep links (`/channels/<peer_id>`), post browser, multi-select re-post/re-upload, and cross-channel duplicate scan modal |
| `assets/metamask.js` | Login/profile MetaMask flow: wallet connect, nonce fetch, `personal_sign`, hidden form POST to `/metamask/callback` |
| `assets/app.css` | Dashboard styling, shared dark/light theme variables, responsive tables, jobs toolbar/pager, grouped duplicate rows |
| `assets/logs.js` | Owner logs page fetch/refresh/filter/auto-scroll client |
| `assets/logs.css` | Owner logs page styling (CSP-safe external stylesheet) |
| `assets/theme.js` | Applies the saved light/dark theme before first paint and wires the nav toggle |
| `bin/setup.php` | CLI fallback that creates runtime directories, `.env`, `SECRETS.txt`; `/setup` is preferred |
| `bin/check.php` | Environment/database/session/daemon health check |
| `bin/daemon.php` | MadelineProto bot daemon entrypoint (systemd target) |
| `bin/login.php` | Bot-token login/session verification |
| `bin/enqueue.php` | CLI job queueing (`local`, `url`, `ytdlp`) |
| `bin/targets.php` | Refreshes the web channel picker cache without restarting the daemon |
| `bin/hash-password.php` | Generates and optionally writes `WEB_PASSWORD_HASH` |
| `deploy/tgapp.service` | systemd unit template (`Restart=always`) |
| `deploy/casaos-compose.yml` | CasaOS `web` + `worker` stack using the prebuilt GHCR image |
| `deploy/nginx-tg.conf` | Optional nginx pretty-route snippet and internal-dir denials for a `/tg` subpath |
| `deploy/nginx-root.conf` | Optional nginx pretty-route snippet and internal-dir denials for a domain-root install |
| `.github/workflows/docker-image.yml` | Multi-arch GHCR build/push (`linux/amd64`, `linux/arm64`) |
| `docs/API.md` | Full HTTP API reference and curl examples |
| `.env.example` | Canonical config template |

## 7. Configuration notes

| Variable | Default / note |
| --- | --- |
| `APP_URL` | `https://tg.example.com`; controls base path and cookie path (set a `/tg` suffix for a subpath install) |
| `TGAPP_RUNTIME` | `/home/tgapp/.tgapp`; must be the same for web and CLI |
| `USER_SESSION_DIR` | `/home/tgapp/.tgapp/user-sessions`; per-user Telegram sessions created by `/telegram` |
| `MAX_FILE_BYTES` | `2147483648` (2 GB); keep at/below the MTProto bot ceiling |
| `WEB_CHUNK_SIZE` | `1048576` (1 MiB); capped at 16 MiB by `Config` |
| `UPLOAD_PARALLEL_CHUNKS` | `8` |
| `DOWNLOAD_PARALLEL_CHUNKS` | `4` |
| `MAX_CONCURRENT_JOBS` | `1` is safest; capped at 4 |
| `MAX_QUEUE` | `500`; full queue returns HTTP 429 |
| `AUTO_REMUX` | `true`; cheap stream copy into MP4 |
| `AUTO_TRANSCODE` | `true`; H.264/AAC transcode keeps incompatible video playable (CPU-heavy) |
| `SPLIT_LARGE` | `true`; oversized videos are stream-copy cut into parts that each fit `MAX_FILE_BYTES` |
| `KEEP_SOURCES` | `false`; if false, downloaded/web temp files are deleted after job completion |
| `ALLOW_YTDLP` | `true` (`ALLOW_YOUTUBE` is still read as a fallback) |
| `ALLOW_PRIVATE_URLS` | `false`; keep false on an untrusted host (SSRF protection) |
| `TARGET_CHANNELS` | comma/space-separated channel IDs or `@usernames` shown in the owner picker; titles come from Bot API `getChat` |
| `ADMIN_IDS` | comma-separated Telegram **user** IDs allowed to control the bot; never put channel IDs here |
| `ALLOW_TELEGRAM_SIGNUP` | `true`; enables `/telegram` registration. New users are still `pending` until the owner approves them at `/users` |
| `API_ID` / `API_HASH` / `BOT_TOKEN` | Telegram credentials; may be supplied as Docker/Compose/CasaOS environment variables (empty by default) instead of `.env` — non-empty env values take precedence, sync into `.env` at container startup, and when all three are set the initial Setup wizard is skipped |
| `WEB_PASSWORD` | optional plaintext login password; convenient as a Docker/Compose variable (and the setup wizard) and takes precedence over `WEB_PASSWORD_HASH` |
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` | optional Google sign-in (`google/auth` OAuth2); both set or both empty — empty disables Google entirely (login button, link UI and `/google` 503). Redirect URI: `APP_URL/google/callback`. Web-only in CasaOS/Docker, synced into `.env` by `bin/setup.php` |
| `WEB_PASSWORD_HASH` | generated hash used when `WEB_PASSWORD` is empty |
| `ALLOWED_LOCAL_ROOTS` | `/home/tgapp`; local/watch/CLI paths must resolve inside this |
| `YTDLP_BIN` | pip-installed yt-dlp (`pip install "yt-dlp[default,curl-cffi]"`), not the distro package; in Docker it is `/usr/local/bin/yt-dlp` (venv `/opt/yt-dlp`) |
| `YTDLP_COOKIES` | optional Netscape cookie file for age/region/bot-check-gated videos; owners upload/remove it in Setup section 6 (stored `<runtime>/yt-dlp-cookies.txt`, 0600; worker restart to apply) or set the path/env directly |
| `WATCH_DIRS` | empty disables the watcher |
| `WATCH_TARGET` | falls back to `DEFAULT_TARGET` |
| `WATCH_STABLE_SECONDS` | `30`; avoids picking up partially copied files |
| `WATCH_RECURSIVE` | `false` |
| `WATCH_EXTENSIONS` | common video/audio/image/PDF/ZIP list; `*` accepts everything |
| `JOB_RETENTION_DAYS` | `30`; terminal jobs pruned hourly |
| `UPLOAD_RETENTION_HOURS` | `24`; abandoned chunk uploads pruned |

After changing `.env`, restart the daemon. PHP-FPM reads `.env` per request, so web-side
settings usually take effect without an FPM restart.

### File upload size limits

- `MAX_FILE_BYTES` defaults to `2147483648` (2 GiB = 2147483648 bytes, the MTProto bot
  ceiling). A 1.98 GiB file is below this and must upload successfully. Oversized **videos**
  are accepted (with `SPLIT_LARGE=true`) and split into parts; oversized non-videos and
  Telegram `file_id` re-sends still fail with a UI-visible error (HTTP 413 with
  `{"error": "File exceeds …"}` from `createUpload()`, `RuntimeException` in `UploadService`,
  shown as a toast by `assets/app.js`).
- The browser uploads in `WEB_CHUNK_SIZE` (1 MiB) slices via `PUT /api/uploads/{id}/{n}`, so
  each HTTP request body is small regardless of total file size. Keep
  `WEB_CHUNK_SIZE <= client_max_body_size` at every nginx/proxy layer. Raising the per-request
  limit to 2 GiB (`docker/nginx.conf` `client_max_body_size 2g`, `docker/php.ini`
  `post_max_size`/`upload_max_filesize` = 2147483648) removes the old 20M ceiling that could
  truncate a non-chunked upload before the app's own size check ran.
- `assets/app.js` `api()` turns any `413` into a clear toast (using the server's JSON `error`
  when present, otherwise a friendly "File exceeds the configured maximum upload size"), so
  an oversized file never fails silently or shows a raw nginx HTML page.

## 8. Database schema (v8)

SQLite file: `/home/tgapp/.tgapp/db/queue.sqlite`

| Table | Purpose |
| --- | --- |
| `jobs` | one upload job; status, source, `user_id`, one or more targets, progress, file metadata, `file_id`, retry state, informational `note` (codec/remux/transcode/fallback reason) |
| `chat_settings` | per-chat default target(s) set by `/target` |
| `targets` | owner channel picker cache: `peer_id`, resolved `title`, optional `username`, `updated_at` |
| `uploads` | in-progress browser/API chunk upload sessions, scoped by `user_id` |
| `users` | Telegram panel accounts: `telegram_id`, phone/name/username, `status`, `session_path`, login timestamps. Owner id `0` is implicit and not stored |
| `user_channels` | per-user admin channels: `peer_id`, title/username, `ready`/`needs_bot` status, `checked_at` |
| `login_attempts` | web login rate limiting by IP |
| `meta` | daemon heartbeat/PID and `daemon_restart_requested` |

Job statuses:

`queued` → `starting` → `downloading`/`probing` → `uploading` → `done`
with `failed` or `canceled` as terminal outcomes.

`Queue::claim()` uses `BEGIN IMMEDIATE` and updates the row only if it is still `queued`, so
multiple web requests are safe, but only one daemon should run.

Schema versions: v1 is the initial schema; v2 adds `jobs.note`; v3 adds the `targets` channel
picker cache; v4 adds `users`, `user_channels`, and `user_id` on `jobs`/`uploads`; v5 adds
`users.google_sub`/`users.google_email` (optional Google sign-in link, unique partial index on
`google_sub`); v6 adds `download_requests`; v7 adds `repost_browses`; v8 adds
`repost_browses.mode`/`next_before_id`/`has_more`; v9 adds `users.metamask_address` (optional
MetaMask wallet link, stored lowercase, unique partial index on `metamask_address`)
(`PRAGMA user_version = 9`). If you add columns/tables, add a new migration step
instead of editing the initial schema only.

User statuses: `pending` (new registration, signed in but confined to Profile until approval),
`active` (approved), `suspended` (signed in but confined to Profile). Channel statuses:
`needs_bot` (bot not verified as admin) and `ready` (verified through Bot API `getChatMember`
with `can_post_messages`).

**User export/import (server migration).** `Users::exportAll()`/`importAll()` plus the
owner **Users** page buttons and `bin/export-users.php`/`bin/import-users.php` move accounts
to a new server without re-approval: the JSON export holds profile + status + the Google link
(`google_sub`, `google_email`) + the MetaMask wallet (`metamask_address`) + `user_channels`
keyed by `telegram_id` (no internal ids, no `session_path`, no sessions, no job history).
Import matches by `telegram_id`; `upsert` updates existing accounts from the file, `skip`
leaves them alone, invalid statuses fall back to `pending`. On import a Google subject or
MetaMask wallet that is already linked to a different local `telegram_id` is dropped from the
imported entry (never stolen); the wallet address is normalized and invalid values are
dropped. `finishTelegramLogin()` only
inserts `pending` for genuinely new `telegram_id`s and `updateProfile()` never touches
status, so an imported `active` user signs in (phone/code once, new session) and keeps
access and channels. `finishTelegramLogin()` keeps a session for non-active accounts and
redirects them to `/profile`, where the nav shows the approval/suspension banner. Treat
export files as secrets (phone numbers).

**Google sign-in (optional).** `GOOGLE_CLIENT_ID`/`GOOGLE_CLIENT_SECRET` (env, `.env`, or Setup
wizard step 5; both or neither, empty = off) enable `google/auth` OAuth2: a signed-in Telegram
user (including pending/suspended) links Google from Profile (`/profile`), then `/google` signs
them in by Google `sub` (`users.google_sub`, unique) — same account/status/channels,
migration-safe via the export above (`google_sub`/`google_email` ride along; a sub owned by
another local user is dropped on import). Google sign-in for a pending/suspended account keeps
the session and lands on Profile with the status banner. Redirect URI is `APP_URL/google/callback` (state stored in
session, verified in callback). Unconfigured ⇒ no login button/link UI and `/google` renders the
login page with 503. No refresh tokens are stored; identity comes from the userinfo `sub`/`email`
right after the code exchange. The owner password login is unaffected.

**MetaMask sign-in.** No env var or server setup is needed; the login page always shows
**Sign in with MetaMask** (the browser needs the MetaMask extension). A signed-in Telegram
user (including pending/suspended) links a wallet from Profile with **Link MetaMask**
(`assets/metamask.js`: `eth_requestAccounts` → `GET /metamask/nonce?mode=link&address=...` →
`personal_sign` → hidden form POST to `/metamask/callback`). `GET /metamask/nonce` builds the
message for the requested wallet with the current UTC date and a random 32-hex-char nonce,
stores it in `$_SESSION['metamask_challenge']` (address, mode, date, nonce, ts; one-time,
10 minute expiry) and returns `{message}` as JSON; `mode=link` requires a signed-in Telegram
user (403 otherwise). Message format (rebuilt server-side in the callback):
`TG Uploader wants you to sign in with your MetaMask wallet:` / address / blank line /
`Sign in request` / `Date: <UTC ISO8601>` / `Nonce: <32 hex random>`.
`POST /metamask/callback` requires CSRF, consumes the stored challenge (mode, address, date,
nonce), checks the posted address matches the challenge and the 10 minute expiry, and verifies
the signature with `EthereumSignature::verify()` (EIP-191 `personal_sign`; accepts v 0/1 and
27/28, recovers the signer with phpseclib4 keccak256 + secp256k1, no new composer package).
Addresses are normalized to lowercase `0x` + 40 hex, so the same wallet in any casing maps to
one user (`users.metamask_address`, unique partial index). `mode=link` calls
`Users::linkMetamask()` (a wallet owned by another user is rejected) and stays on Profile with
a notice; login mode (`findByMetamaskAddress()`) signs in by wallet, touches `last_login_at`,
and lands active users on `/` and pending/suspended users on `/profile` with the status
banner (same session model as Google; pending/suspended keep the session but stay confined).
A wallet not linked to any user, a rejected signature, an expired/unknown challenge or a
missing extension renders an error (callback failures 403, non-POST 405; `/metamask/nonce`
returns JSON errors 403 for `mode=link` without a Telegram session and 422 for a bad address;
`metamask.js` also catches MetaMask code 4001). Profile action `metamask_unlink` calls
`Users::unlinkMetamask()`.

**Profile + account deletion.** `/profile` (Telegram users only; dashboard nav) shows account
details, the Google and MetaMask link/unlink panels, and a danger zone. Delete (confirmation checkbox) calls
`Users::delete()`, which now purges the user row, `user_channels`, **all** `jobs`/`uploads` for
the user in one transaction and returns session path + job/upload ids so
`App::removeUserFiles()` can remove the `.madeline` session dir, chunk-upload dirs and
`job-<id>-*` tmp files (all path-guarded to their runtime dirs; local source files outside the
runtime are never touched). The owner **Users** delete uses the same purge. `isAuthed()` still
requires `active` for the panel, but `validatePrincipal()` keeps pending/suspended Telegram
sessions alive (ua_hash-checked), `confineLimitedSession()` redirects every route except
`/profile`, `/google`, `/google/callback`, `/metamask/nonce`, `/metamask/callback` and `/logout` back to Profile, and
`sessionTelegramUser()` resolves the row regardless of status. A deleted-elsewhere account is
logged out. After deletion the user is signed out; re-login creates a fresh `pending` row.

Useful inspection commands:

```bash
sqlite3 /home/tgapp/.tgapp/db/queue.sqlite \
  'select id,user_id,status,source_type,file_name,progress,error from jobs order by id desc limit 10;'

sqlite3 /home/tgapp/.tgapp/db/queue.sqlite \
  'select id,telegram_id,username,status,last_login_at from users order by id;'

sqlite3 /home/tgapp/.tgapp/db/queue.sqlite \
  'select user_id,peer_id,title,status from user_channels order by user_id;'

sqlite3 /home/tgapp/.tgapp/db/queue.sqlite \
  'select key,value from meta;'
```

## 9. Bot commands

Admin commands are restricted to `ADMIN_IDS` (Telegram **user** IDs). `/id` replies to any
sender; other commands from unknown users get “Not authorized”. Media/messages from unknown
users are ignored unless they contain an explicit command. Approved Telegram users use the
web panel (`/channels`) to discover their own channels; the bot commands below are the owner
control path.

| Command | Action |
| --- | --- |
| `/start` or `/help` | Show the help text |
| `/target <name\|id>[, ...]` | Set one or more targets for this chat; `/target` alone shows current |
| `/channels` or `/targets` | Refresh/list known channels with titles and IDs |
| `/upload <url> \| <caption>` | Queue a direct URL or a `yt-dlp`-supported page; in a channel/group with no saved `/target`, uploads back to that same chat |
| `/upload --document <url> \| <caption>` | Force document |
| `/queue` or `/jobs` | Show ten most recent jobs |
| `/status <id>` | Show one job |
| `/cancel <id>` | Cancel a queued/running job |
| `/retry <id>` | Retry a failed/canceled job |
| `/id` | Show chat, sender, message IDs (available to any sender) |

In the bot's private chat, sending/forwarding a video, audio file (`Audio`/`Voice` media or
an audio document), GIF, round video, or document queues it; the media caption becomes the
Telegram caption. Media posted in channels/groups is ignored silently (no queued duplicate,
no "Unsupported media type" reply) — only explicit commands such as `/upload` act there.
Audio-only local/web/URL files are sent with `sendAudio` in `auto` kind, or with
`kind=audio`.

Targets can be `@username`, a numeric ID such as `-100...`, or a `t.me` link; the bot
normalizes common forms. Multiple targets are comma/space separated. The bot must be a
member/admin of every target and, for channels, have "Post messages" permission. Numeric IDs
are the most reliable for private channels; the web panel resolves and displays titles.

## 10. HTTP API and web routes

Base pattern (root install; add a `/tg` prefix if `APP_URL` includes it):

```text
https://tg.example.com/<route>
```

Examples:

```text
https://tg.example.com/login
https://tg.example.com/setup
https://tg.example.com/telegram
https://tg.example.com/channels
https://tg.example.com/api/v1/health
https://tg.example.com/api/v1/jobs/42
```

The legacy `https://tg.example.com/index.php?r=%2Flogin` form is still accepted.

Web pages:

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/` | Dashboard (owner or approved Telegram user) |
| `GET/POST` | `/login` | Owner password login |
| `POST` | `/logout` | End session (CSRF required) |
| `GET/POST` | `/setup` | First-run/password/Telegram config, owner only; includes **Restart worker** |
| `GET/POST` | `/telegram` | Telegram phone → code → optional 2FA sign-in |
| `GET/POST` | `/channels` | Owner: the **Channels** page (bot channel list, Browse posts modal via `/channels/<peer_id>`, re-post/re-upload, Duplicate files modal; `/api/repost/*` endpoints). Non-owner: **My channels** (user’s admin channels + refresh) |
| `GET` | `/channels/<peer_id>` | Owner Channels page with that channel’s posts modal open (`repost.js` reads the peer from the path); non-owners are sent to `/channels` |
| `GET` | `/repost` | Old owner Repost URL: 303 redirect to `/channels` (or `/channels/<peer_id>` when `?channel=...` is present), other query params kept |
| `GET` | `/google` | Start Google sign-in (`mode=link` links to the signed-in Telegram user); 503 when not configured |
| `GET` | `/google/callback` | Google OAuth callback (state checked, links or signs in) |
| `GET` | `/metamask/nonce` | Return a fresh MetaMask sign-in message (JSON) for `address` and `mode=login\|link`; stores a one-time 10 minute challenge in the session |
| `POST` | `/metamask/callback` | Verify the signed message (CSRF required) and link the wallet (`mode=link`) or sign in by wallet |
| `GET/POST` | `/profile` | Telegram user’s profile, Google/MetaMask link/unlink, and self-service account deletion (purges user, channels, jobs, uploads, session files); owner goes to dashboard; pending/suspended stay signed in and can only use Profile (with a status banner below the nav) |
| `GET/POST` | `/users` | Owner user approval/suspend/delete |
| `GET` | `/logs` | Owner logs page (daemon/worker/bot/web/MadelineProto tails) |

All panel pages (`/`, `/setup`, `/channels`, `/profile`, `/users`) render the same sticky top
navigation (`App::renderSiteNav()`): brand/logo, the section links for the current role (owner:
Dashboard/Channels/Users/Logs/Setup; Telegram user: Dashboard/My channels/Profile;
pending/suspended: Profile only), the current section highlighted with `aria-current="page"`,
and Log out. Pending and
suspended accounts also get a status banner directly below the nav; other routes redirect them
to Profile. The dashboard also shows the daemon + current-user pills there. Auth pages
(`/login`, `/telegram`) stay standalone.

### `/api/v1` (Bearer token, owner scope)

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/health` | unauthenticated minimal health |
| `GET` | `/api/v1/health` | authenticated health, tools, queue, config |
| `POST` | `/api/v1/jobs` | queue URL/yt-dlp job |
| `GET` | `/api/v1/jobs` | list jobs (`limit`, `offset`, `status`) |
| `GET` | `/api/v1/jobs/<id>` | job details |
| `GET` | `/api/v1/jobs/<id>/wait` | long-poll up to ~55s |
| `POST` | `/api/v1/jobs/<id>/cancel` | cancel job (`{"force":true}` supported) |
| `DELETE` | `/api/v1/jobs/<id>` | delete job (active requires `force`) |
| `DELETE` | `/api/v1/jobs` | delete jobs by status/scope |
| `GET` | `/api/v1/targets` | cached channel titles for the web picker |
| `POST` | `/api/v1/uploads` | initialize chunked upload |
| `PUT` | `/api/v1/uploads/<id>/<index>` | upload raw chunk |
| `POST` | `/api/v1/uploads/<id>/complete` | assemble and queue |
| `DELETE` | `/api/v1/uploads/<id>` | discard upload |

Authentication: `Authorization: Bearer <API_TOKEN>` or `X-API-Token`. API v1 is treated as
owner scope (`user_id = 0`), so it can see/queue all targets; per-user scoping applies to the
web session API.

### Internal web API (session + CSRF)

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/me` | auth state + CSRF token |
| `GET` | `/api/stats` | stats/daemon/config |
| `GET` | `/api/targets` | cached channel titles/default target |
| `GET` | `/api/jobs` | list jobs (`limit`,`offset`,`status`) with paging metadata |
| `POST` | `/api/jobs` | queue URL job |
| `GET` | `/api/jobs/<id>` | job details |
| `POST` | `/api/jobs/<id>/cancel` | cancel (`{"force":true}` supported) |
| `POST` | `/api/jobs/<id>/retry` | retry |
| `DELETE` | `/api/jobs/<id>` | delete job (active requires `force`) |
| `DELETE` | `/api/jobs` | delete jobs by status/scope (clear list) |
| `GET` | `/api/repost/channels` | owner-only bot channels visible to the shared bot |
| `GET` | `/api/repost/duplicates` | grouped cross-channel duplicates plus per-channel scan status |
| `POST` | `/api/repost/duplicates/scan` | queue a fresh snapshot of every bot channel for duplicate detection |
| `GET` | `/api/logs` | owner-only log tail (`file`,`lines`,`q`) |
| `POST` | `/api/logs/clear` | owner-only truncate selected log file |
| `POST` | `/api/uploads` | initialize upload |
| `PUT` | `/api/uploads/<id>/<index>` | raw chunk |
| `POST` | `/api/uploads/<id>/complete` | complete |
| `DELETE` | `/api/uploads/<id>` | discard |

Web writes require the CSRF token from `/api/me` or the dashboard page.

Chunk rules:

- raw bytes, not multipart
- exact `Content-Length` for every chunk
- optional `X-Chunk-SHA256: <lowercase hex>`
- chunks may arrive in any order
- assemble only after all chunks exist

After a job completes, `jobs.file_id` / `file_unique_id` contain the Bot API identifiers. The
API can return them, but there is currently **no direct `/api/v1` endpoint to queue a
pre-existing `file_id`**; forwarding media to the bot is the supported re-send path. (The owner
Channels page `/channels` (owner) is the exception: it re-posts a *channel post's* media by
`file_id` — the
worker snapshots a channel's recent media posts into schema-v7 `repost_browses` over MTProto
(`ChannelBrowseService`, one browse at a time in the queue tick; bot sessions cannot use
`messages.getHistory`/`getFullDialogs`, so it pages raw `messages.getDialogs` for the dialog's
`top_message` and probes backwards with `channels.getMessages`). The page lists bot-visible
channels; **Browse posts** opens a modal whose left pane holds a native
`<select multiple>` for destinations (height-capped to fit the screen; the list scrolls inside)
plus the keep-caption toggle, and whose right pane lists the snapshot posts. Posts are
multi-selectable (checkboxes, Shift+click for a range, Select all/Clear); video/GIF posts show a
64×40 preview thumbnail the worker downloads while snapshotting (best ≤320px Telegram thumb into
`THUMB_DIR`/`repost-thumbs/`, 0600, pruned after 24h) served owner-only at
`GET /api/repost/thumb/{peer}/{message_id}`. The modal card uses the available screen height; on
desktop the posts pane scrolls while the left Re-post-to/keep-caption pane stays visible, and on
mobile the panes stack and scroll normally. The footer (summary + **Re-upload** + **Re-post**)
stays pinned at the bottom.
Endpoints: `GET /api/repost/channels`, `POST /api/repost/browse` (queue a snapshot),
`GET /api/repost/browse/{peer}` (poll it), `POST /api/repost/browse/more` (load the next older
50 posts: schema-v8 append mode keeps the loaded posts and continues below the stored
`next_before_id` cursor — the lowest message id not yet scanned — until `has_more` flips false at
the channel start; a failed append keeps the already-loaded posts ready with the error noted),
`POST /api/repost` with
`{source_peer, message_ids[], targets[], keep_caption}` enqueues one `source_type=telegram` job
per selected post by stored `file_id` (max 50 posts, max 20 destinations, all posts validated
before anything is queued; legacy singular `message_id` accepted; **empty `targets` now means
the source channel itself**). `POST /api/repost/reupload` with `{source_peer, message_ids[]}`
instead enqueues `source_type=reupload` jobs: the worker downloads the original post's file
(`UploadService::downloadOriginal()`), uploads it fresh into the same channel through the normal
local pipeline (ffprobe-generated thumbnail; posts stored as documents with a `video/*` mime are
promoted to `video` so Telegram generates a preview), then deletes the original post
(`deleteOriginalPost()`). Use Re-upload to fix posts that have no preview image.)

The **Duplicate files** button opens a second owner-only modal for a scan across **all**
bot channels, not just the selected source. `POST /api/repost/duplicates/scan` queues a fresh
`repost_browses` snapshot for every target (one worker browse at a time); the previous snapshot
is kept until each refresh finishes, so old groups stay visible during the scan. `GET
/api/repost/duplicates` reads every snapshot and groups posts by the stable Bot API
`file_unique_id` (same file across chats/bots, unlike `file_id`). The UI shows per-channel
status plus one card per duplicate file, with a post-like row for each copy (channel, message
link, filename, size/date, caption and thumbnail where available). Groups are sorted by copy
count, channel count and size; copies are sorted by channel/message id. The scan button is
idempotent enough for repeated clicks: a channel already `fetching` is left alone, and the
worker replaces snapshots as each queued browse completes.

The dashboard **download** button (next to the Result column's `file_id`) downloads a finished
job's file back to the browser in two steps, because Bot API `getFile` downloads cap at 20 MB
while uploads reach 2 GB: `POST /api/jobs/{id}/download` pins the job's `file_id` into the
schema-v6 `download_requests` table, the worker claims it in its queue tick (one at a time,
next to uploads) and stages the file into `DOWNLOAD_DIR/job-{id}.bin` over MTProto — preferring
the original posted message by `resolved_peer` + `message_id` for a fresh file reference, with
a document built from the `file_id` as fallback — and `GET /api/jobs/{id}/download/file` serves
it once (single-range requests supported), deleting the staged file and request row afterwards.
Staged files/requests that are never picked up expire after 24h (`DownloadService::cleanupStale`,
run hourly by the worker). Ownership uses the same `getOwnedJob()` check as cancel/retry.

## 11. Non-obvious implementation decisions and past fixes

Keep these when rebuilding or refactoring:

- **Uploads use the shared bot token only.** The worker’s MadelineProto upload session logs
  in with `BOT_TOKEN`. Optional `/telegram` user sessions are for channel discovery and never
  perform uploads.
- **Telegram re-send uses an explicit `inputDocument`.** MadelineProto's high-level
  `BotApiFileId` path produced `MEDIA_INVALID`. `UploadService::sendTelegramFileId()` decodes
  the Bot API file ID and sends `messages.sendMedia` with `inputDocument`. The re-sent media is
  a document, not a video.
- **Path-based routes.** Generated links use the path form (`/profile`, `/api/v1/jobs`) from
  `APP_URL`; legacy `?r=%2F...` URLs remain accepted. The Docker nginx and
  `deploy/nginx-*.conf` snippets rewrite clean paths to the front controller.
- **1 MiB browser chunks.** Designed for nginx's default body limit. Keep
  `WEB_CHUNK_SIZE <= client_max_body_size`; 413 means the body limit is too small.
- **Password hash writer uses `preg_replace_callback`.** bcrypt hashes contain `$`, which
  `preg_replace` would treat as backreferences and corrupt. Do not "simplify" this back to
  `preg_replace`.
- **`SourceResolver` must use `$this->config->downloadDir`.** An earlier bug used
  `$this->downloadDir`, which does not exist.
- **Only one MadelineProto process.** The session is locked. Stop systemd/the daemon before
  `bin/login.php` or a second daemon.
- **SQLite WAL + `BEGIN IMMEDIATE` claim.** Multiple web requests are fine; multiple daemons
  are not.
- **`bin/check.php` checks the CLI SAPI.** The web FPM pool is a different PHP version/user;
  verify FPM extensions and file permissions separately.
- **`index.php` has a hard-coded fallback log path** to
  `/home/tgapp/.tgapp/logs/web.log`. Update it if the runtime path changes.
- **`ALLOWED_LOCAL_ROOTS` is enforced with `realpath()`**. Watcher skips symlinks. Do not rely
  on path prefixes alone if you rewrite the check.
- **URL downloads are SSRF-filtered.** Private/loopback/link-local/CGNAT ranges are blocked
  unless `ALLOW_PRIVATE_URLS=true`.
- **The watcher state file de-duplicates on `path + size + mtime`.** Replacing a file with the
  same size/mtime may not queue it; delete `/home/tgapp/.tgapp/watch-state.json` or touch the
  file if needed.
- **`KEEP_SOURCES=false`** deletes downloaded/web temp files but never deletes original local
  files.
- **Oversized videos are split, not rejected.** With `SPLIT_LARGE=true` (default) the ingest
  guards use `Config::maxSourceBytes()` instead of `MAX_FILE_BYTES`; `VideoSplitter::plan()`
  fills all but the last two parts completely and halves the remainder (7 GiB → 2+2+1.5+1.5).
  `ffmpeg -c copy -f segment -segment_times …` cuts on keyframes, so sizes are approximate;
  any part that still exceeds the ceiling is re-cut with 15% headroom (max depth 4). Parts
  are posted sequentially with `.part1ofN` names and `Part 1/N` captions, and the dashboard
  shows overall progress across parts. Videos only — oversized non-video files still fail.
- **Multi-target jobs prepare once.** `UploadService` resolves all targets, downloads/probes/
  remuxes/transcodes the source once, then sends the prepared file to each peer. Telegram
  re-sends reuse the existing `file_id`. A job is `done` only if every target succeeds; a
  partial failure reports the delivered count in `error`.
- **Bots cannot call `messages.getDialogs`.** The target picker is populated by
  `TargetRegistry`, which calls Bot API `getChat` for `TARGET_CHANNELS`, `DEFAULT_TARGET`,
  cached targets, and channel IDs seen in job history. Remove or bypass that call and the web
  picker will be empty.
- **Job retries** use exponential backoff (`15s * 2^(attempt-1)`, capped at 600s) up to
  `max_attempts` (default 3). A multi-target job retry may resend to targets that already
  succeeded; check the partial-failure message first.
- **The daemon heartbeat** is written every queue tick (2s). The panel/check considers it
  stale after 15s and recovers stale jobs after 300s.
- **Job heartbeat during reupload/downloads.** `recoverStale()` re-queues active jobs whose
  `heartbeat_at` is stale. Reupload/source-download progress callbacks now refresh
  `heartbeat_at` (not just progress bytes), preventing an in-progress reupload from being marked
  stale and re-queued while the worker is still running it. If a duplicate/stuck row remains,
  use the dashboard force-cancel/delete actions (or cancel it in DB) and restart the daemon to
  clear the orphan in-memory task.
- **Jobs dashboard management.** The jobs list supports paging/filter (`offset/status`), force
  cancel (`POST /api/jobs/<id>/cancel {"force":true}`), single-job delete, and bulk clear
  (`DELETE /api/jobs`). Active-job delete requires force (cancel + delete).
- **Owner Repost page is now Channels.** The owner page lives at `/channels` (title/nav
  "Channels"); non-owners keep `/channels` as "My channels". Each channel row's **Browse posts** is a real link to
  `/channels/<peer_id>`: plain click opens the modal, modified click opens a new tab,
  and `repost.js` reads the peer from the path on load and pushes/pops history ("`/channels`"
  ↔ "`/channels/<peer_id>`") when the modal opens or closes. The server routes
  `/channels/<peer_id>` to the owner Channels page. `App::redirectToChannels()` 303-redirects
  both old forms (`/repost?channel=<peer_id>`, `/channels?channel=<peer_id>`) to the path
  form and keeps other query params; `repost.js` has no query-string fallback. Internal names did not change: `/api/repost/*` endpoints, `repost_browses` table,
  CSS ids and JS names stay as they are.
- **Owner logs page.** `/logs` (owner-only) tails files from `$config->logDir` via `/api/logs`.
  Because the app CSP is `script-src 'self'; style-src 'self'`, the page uses external
  `assets/logs.js` and `assets/logs.css` (no inline script/style).
- **The web session cookie path** is `APP_URL`'s path (`/` at the domain root, `/tg` for a
  subpath install). Changing `APP_URL` changes the cookie path and generated links.
- **Setup is owner-only and writes `.env`.** `/setup` edits the runtime file; `index.php`/`App`
  calls `Config::resetInstance()` so changes apply on the next request without an FPM restart.
  The worker still needs a restart for path/config changes, hence the restart button.
  Non-empty `API_ID`/`API_HASH`/`BOT_TOKEN` process env vars (Docker/CasaOS) override the
  saved values and make `telegramConfigured()` true (wizard skipped); empty ones are
  ignored so wizard-saved `.env` values remain effective. See `Config::processEnvSnapshot()`.
- **MetaMask verification is pure PHP.** `EthereumSignature` verifies EIP-191 `personal_sign`
  with the existing transitive `phpseclib4` dependency (keccak256 + secp256k1 recovery); no new
  composer package. The signed message (current UTC date + 32-hex random nonce) is built on
  the server in `/metamask/nonce`, stored once in the session (10 minute expiry), and rebuilt
  in `/metamask/callback`; a replayed or old challenge fails. Wallets are stored lowercase and
  one wallet links to at most one user.
- **Telegram users are separate from the bot.** `/telegram` performs phone/code/2FA login and
  stores a per-user MadelineProto session in `user-sessions/`; uploads still go through the
  shared bot token/session. This is discovery/login only, not a second uploader.
- **New users are pending.** `Users::create()` inserts `pending`; `/users` approval changes
  it to `active`. Pending and suspended users stay signed in but are confined to Profile
  (Google link/unlink + account deletion) and cannot queue. Do not auto-approve public signups
  on an untrusted host.
- **Per-user channels are verified, not trusted.** `/channels` lists channels where the user
  is an admin, then `BotApi::isBotAdmin()` marks each `ready` only when `getChatMember`
  confirms the bot can post. Non-owner jobs to `needs_bot`/unknown channels are rejected.
- **API v1 is owner-scoped.** `App::$apiMode` bypasses Telegram-user scoping; keep the bearer
  token private. The web session API enforces the current user id.
- **Restart worker is a flag, not a kill.** The web writes `daemon_restart_requested`; the
  daemon checks it between queue ticks and exits when no job is running. A supervisor
  (`Restart=always` or Docker restart policy) starts it again. A bare daemon will stay down.
- **One worker per bot token.** The shared bot session is locked. Stop the host service before
  starting the CasaOS worker (or use a separate bot token).
- **Prebuilt images are the CasaOS path.** CI publishes `ghcr.io/ciabutas/tgu` for amd64/arm64;
  CasaOS pulls it. Local builds are for development only.
- **MadelineProto v8 sessions are directories.** Session checks accept `*.madeline`
  directories; there is no `API::serialize()` to call. The daemon forces the file logger to
  an absolute path because the default logger can crash-loop under systemd/Docker.
- **Per-user channel peer IDs must not be double-prefixed.** Normalize `-100...` IDs once;
  a value like `-100-1001234567890` is invalid and will fail target resolution.
- **URL Auto mode falls back to yt-dlp.** Direct download is attempted first; HTML responses
  or direct HTTP failures retry with `yt-dlp` when `ALLOW_YTDLP=true`. `ALLOW_YOUTUBE` is a
  legacy alias. Some sites need `YTDLP_COOKIES`. Wrapper pages that embed another video
  (for example `<source type="video/youtube">`) can make yt-dlp fail with an "unsafe
  extension" error; the resolver then asks yt-dlp for the embedded URL it selected and
  retries against that URL.
- **Bot `/upload` jobs queued in a channel/group target that same chat** unless `/target`
  was saved for the chat; private chats use `DEFAULT_TARGET`, and direct media only queues
  from the private chat. Status/failure text is not edited into
  channels/groups — the temporary queued notice is deleted on completion/failure when the
  bot can delete it, and the original `/upload` command post (`command_chat_id` /
  `command_message_id` in `source_meta`) is deleted after a successful upload. Errors stay
  in the web panel/logs. Internal reports go only to positive (user) report-peer IDs.
- **CSP-safe UI only.** Do not add inline `style="..."` or inline scripts; use classes in
  `assets/app.css` and handlers in `assets/app.js` / `assets/theme.js`, otherwise the app
  CSP blocks them.
- **Sticky nav + responsive tables.** Every panel page uses `App::renderSiteNav()`, which
  includes the light/dark theme toggle (choice stored in `localStorage["tgapp-theme"]`; the
  dark palette stays the default). The global `table { min-width: 860px }` exists for the
  wide dashboard jobs table; narrow pages
  (Profile, My channels) override it via `.setup-card table { min-width: 0 }` and stack with
  `.stack-table` at ≤620px, so they never show a horizontal scrollbar on mobile. The dashboard
  jobs table itself becomes a card grid at ≤860px (ID, status, target and action on top; file
  below; progress as `PROGRESS [bar] 42%`; result as `RESULT: …`); target names link to the
  channel posts view (`/channels/<peer_id>`). `renderJobs()` in `app.js` supplies the
  `job-*` classes/labels — keep them if you change the columns.

## 12. Troubleshooting matrix

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| Panel shows the parent site's page for `/login` or `/tg/login` | nginx does not rewrite the path-based routes | Install `deploy/nginx-root.conf` (root) or `deploy/nginx-tg.conf` (subpath) and match `APP_URL` |
| Browser upload 413 with "File exceeds …" | file > `MAX_FILE_BYTES` (2 GiB ceiling) | Expected: split the file; the panel shows the limit in the toast |
| Browser upload 413 with no clear message | chunk > nginx `client_max_body_size` (or proxy limit) | Lower `WEB_CHUNK_SIZE` to `524288` or raise the nginx/proxy limit |
| Login always fails | wrong `WEB_PASSWORD_HASH`, cookie path, or FPM cannot write session dir | Reset with `php bin/hash-password.php 'new-password' --write`; check `APP_URL` and `web-sessions` permissions |
| Login rate-limited | 8 failed attempts per IP in 15 min | Wait, or clear `login_attempts` for your IP |
| Bot rejects everyone | `ADMIN_IDS` empty or wrong numeric ID | Send `/id`, add `sender_id` to `ADMIN_IDS`, restart |
| `No target configured` | `DEFAULT_TARGET` empty and no `/target` | Set `DEFAULT_TARGET` or `/target @channel` |
| `Cannot resolve target` | bot not admin/member, wrong ID, or private invite link | Add bot as admin with post permission; prefer numeric `-100...` |
| Web channel picker is empty | `TARGET_CHANNELS` empty, Bot API unreachable, or targets table not refreshed | Set `TARGET_CHANNELS`, run `php bin/targets.php` or bot `/channels` |
| Job sent twice after retry | multi-target partial failure then retried | Check the job `error`/`note`; remove already-delivered targets before retry |
| `MEDIA_INVALID` on re-send | expired `file_reference` or high-level `BotApiFileId` path | Keep `inputDocument` path; re-fetch/forward the media again |
| Video arrives as a document | codec/container not Telegram-compatible (often AV1/VP9/Opus from YouTube) | Keep `AUTO_REMUX=true` and `AUTO_TRANSCODE=true`; `yt-dlp` prefers H.264/AAC where available; the job `note`/panel explains the fallback |
| yt-dlp site fails | outdated `yt-dlp`, missing cookies, region/age/login restriction | Reinstall `yt-dlp[default,curl-cffi]` via pip; upload cookies in Setup section 6 / set `YTDLP_COOKIES`; keep `ALLOW_YTDLP=true` |
| CasaOS worker offline after deploy | old image without the fix, missing credentials in `/data/.env` **and** container env (`API_ID`/`API_HASH`/`BOT_TOKEN`), stale bot session, or host worker owns the token | Pull a current `ghcr.io/ciabutas/tgu`, check `/setup` and both services' environment, inspect `docker logs tg-uploader-worker`, stop the host worker |
| Setup **Restart worker** leaves it down | no supervisor (bare `php bin/daemon.php`) | Use systemd `Restart=always` or Docker restart policy; then start the worker |
| Telegram user stays pending | new registrations require owner approval | Open `/users` as owner and click **Approve** |
| User sees `add bot as admin` | Bot API could not verify `getChatMember` or bot lacks post permission | Add the bot as channel admin with “Post messages”, then click **Refresh channels** |
| User cannot queue to a channel | channel is `needs_bot`, not in `user_channels`, or user is suspended | Refresh `/channels`, verify bot admin, approve/unsuspend the user |
| Bot replies “Not authorized” | sender is not in `ADMIN_IDS` (or a channel ID was put there) | Put only Telegram **user** IDs in `ADMIN_IDS` and restart; `/id` still works |
| Worker crash-loops on MadelineProto logger | v8 logger path under systemd/Docker | Keep the absolute `Logger::FILE_LOGGER` path and guarded `mkdir` in `bin/daemon.php` |
| Daemon offline in panel | service stopped, session lock, or stale heartbeat | `systemctl --user status tgapp` (or `systemctl status tgapp`); check logs; ensure no second daemon |
| `Could not read the lightstate file, check logs!` on Refresh channels | user session last written by a **newer PHP** than the web FPM (e.g. an 8.4 CLI probe re-stamped it while web runs 8.3); MadelineProto stamps sessions with the writer's PHP version and refuses newer ones | Align interpreters: probe user sessions only with the web's PHP (on this host: `php8.3` with a PATH whose `php` also resolves to 8.3, since MadelineProto spawns its IPC worker via `php` on PATH). To repair: back up `user-sessions/`, set the minor-version stamp byte (offset `len("<?php __HALT_COMPILER();")+2`) in `lightState.php`/`safe.php`/`ipcState.php` to the web minor, then open once under the web PHP so it re-saves natively. `TelegramLogin` now translates this vendor error into a plain explanation |
| `database is locked` | multiple daemons or NFS/unsafe storage | Run one daemon; keep SQLite on local disk |
| CLI warning `JIT is incompatible ... JIT disabled` | Xdebug loaded in PHP 8.4 CLI + OPcache JIT buffer | Add `/etc/php/8.4/cli/conf.d/99-no-jit.ini` with `opcache.jit=disable` and `opcache.jit_buffer_size=0`; or disable Xdebug for CLI |
| `hash-password.php --write` corrupts hash | old `preg_replace` with `$` backreferences | Keep the `preg_replace_callback` implementation |

### PHP CLI JIT warning fix

Current CLI PHP 8.4 has Xdebug loaded and an OPcache JIT buffer configured. Xdebug overrides
`zend_execute_ex()`, so JIT cannot start.

CLI-only fix (keeps Xdebug available):

```bash
printf '%s\n' 'opcache.jit=disable' 'opcache.jit_buffer_size=0' \
  | sudo tee /etc/php/8.4/cli/conf.d/99-no-jit.ini >/dev/null
php -v
```

Alternative: disable Xdebug for CLI only:

```bash
sudo mv /etc/php/8.4/cli/conf.d/20-xdebug.ini \
        /etc/php/8.4/cli/conf.d/20-xdebug.ini.disabled
```

The warning is harmless; JIT is simply disabled.

## 13. Logs and monitoring

```bash
# systemd (system unit)
journalctl -u tgapp -f
journalctl -u tgapp -n 100 --no-pager

# systemd (per-user unit)
journalctl --user -u tgapp -f
journalctl --user -u tgapp -n 100 --no-pager

# Docker/CasaOS
docker logs -f tg-uploader-worker
docker logs -f tg-uploader-web

# app logs
tail -f /home/tgapp/.tgapp/logs/daemon.log
tail -f /home/tgapp/.tgapp/logs/bot.log
tail -f /home/tgapp/.tgapp/logs/worker.log
tail -f /home/tgapp/.tgapp/logs/web.log

# health
php bin/check.php
curl -fsS 'https://tg.example.com/health'
curl -fsS 'http://<casaos-ip>:8035/health'
```

Important: `/home/tgapp/.tgapp/logs/daemon.out` only exists for the temporary
`nohup` daemon. The systemd unit logs to the journal.

## 14. Security / operations checklist

- [ ] `/home/tgapp/.tgapp` is `0700`; `.env` and `SECRETS.txt` are `0600`.
- [ ] `SECRETS.txt` is deleted after the password/token is stored in a password manager.
- [ ] `ALLOW_PRIVATE_URLS=false` unless the host is fully trusted.
- [ ] `ALLOWED_LOCAL_ROOTS` is as narrow as practical.
- [ ] nginx denies `/bin/`, `/src/`, `/bot/`, `/vendor/`, `/deploy/`, `/docs/`, `/docker/` (or the same paths under `/tg/`).
- [ ] Only one daemon/worker uses the bot token and MadelineProto session.
- [ ] `ADMIN_IDS` contains only Telegram user IDs (no channel IDs, no duplicates).
- [ ] `WEB_PASSWORD` is strong and not the generated default; rotate if leaked.
- [ ] `ALLOW_TELEGRAM_SIGNUP` is intentional; the owner reviews pending users at `/users`.
- [ ] API v1 bearer token is private; `/api/v1` is owner-scoped.
- [ ] `API_TOKEN` is rotated if it leaks.
- [ ] `WEB_PASSWORD_HASH` is regenerated with `bin/hash-password.php` if it leaks.
- [ ] Backups include `.env`, `sessions/`, `user-sessions/`, SQLite DB, and `watch-state.json` if used.
- [ ] CasaOS is running a current `ghcr.io/ciabutas/tgu` image, not a local/old build.
- [ ] No real tokens, password hashes, API hashes, bot tokens, or private channel IDs are committed.
- [ ] UI changes use CSP-safe classes (no inline styles/scripts).
- [ ] `yt-dlp` is updated when a site's extractor breaks.

## 15. Rebuild verification checklist

- [ ] `composer install` succeeds with PHP 8.3+ 64-bit.
- [ ] `php bin/check.php` reports `0 failure(s), 0 warning(s)`.
- [ ] `php bin/login.php` logs in as the bot.
- [ ] `systemctl is-active tgapp` or `systemctl --user is-active tgapp` returns `active`.
- [ ] `/health` returns `ok: true` and a fresh daemon heartbeat.
- [ ] `/api/v1/health` works with the Bearer token.
- [ ] Web login works at `https://tg.example.com/` (or CasaOS port 8035).
- [ ] `/setup` saves config; **Restart worker** brings the worker back online.
- [ ] Telegram `/telegram` login registers a pending user, lands on `/profile` with the approval banner, and can link Google/MetaMask/delete while other routes redirect to Profile; owner approves at `/users`.
- [ ] `/profile` **Link MetaMask** stores the lowercase wallet address; **Unlink MetaMask** clears it; a wallet linked to another user is rejected. `/login` **Sign in with MetaMask** asks for a fresh message (date + nonce) on every try, signs in the linked user, and rejects a changed message or wrong wallet.
- [ ] Owner `/channels` lists bot channels; **Browse posts** links to `/channels/<peer_id>`, opens in a new tab on modified click, and opening that URL reopens the modal; closing the modal returns the URL to `/channels`; `/repost?channel=...` redirects to `/channels/<peer_id>` and `/channels?channel=...` redirects to `/channels/<peer_id>`.
- [ ] `/users` export downloads JSON; importing it into a fresh install preserves statuses/channels and an imported `active` user can sign in without re-approval (CLI: `bin/export-users.php` / `bin/import-users.php`).
- [ ] `/profile` shows Google link/unlink (only with Google configured), MetaMask link/unlink, and Delete account; confirming deletion removes the user, channels, jobs, uploads, wallet link, and session files, and signs out. My channels no longer shows the Google/MetaMask panels.
- [ ] Setup section 6 uploads a real `cookies.txt` (0600 in runtime dir, `YTDLP_COOKIES` set, worker restarted) and a gated yt-dlp job then succeeds; Remove clears both.
- [ ] `/channels` refresh marks bot-admin channels `ready`; others `needs_bot`.
- [ ] Owner dashboard sees all jobs; a Telegram user sees only their own.
- [ ] A non-owner cannot queue to an unknown or `needs_bot` channel.
- [ ] Small browser upload completes and returns a `file_id`.
- [ ] Bot `/start`, `/id`, `/target`, `/channels` work; unknown senders get “Not authorized”.
- [ ] Web picker shows channel titles rather than numeric IDs.
- [ ] Selecting two channels sends one media item to both.
- [ ] Forwarded/sent media is re-sent to the target.
- [ ] Direct URL, Auto, and yt-dlp jobs complete.
- [ ] Failed job can be retried and canceled.
- [ ] Watch a test folder queues a stable new file exactly once.
- [ ] Target channel actually contains the uploaded media.
- [ ] CasaOS stack pulls the GHCR image and both containers stay healthy.
- [ ] Queue is empty or intentionally clean after smoke tests.
