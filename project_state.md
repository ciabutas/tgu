# Project State — TG Uploader

Last updated: **2026-12-08**

This file is a rebuild/operations cheat sheet. It intentionally contains **no real
credentials**. Secrets live only in:

- `/home/tgapp/.tgapp/.env` — runtime configuration and Telegram credentials
- `/home/tgapp/.tgapp/SECRETS.txt` — generated web password and API token

> If this file is inside the web root, do not add tokens, password hashes, API hashes, bot
> tokens, or private channel IDs to it.

## 1. What this project is

A self-hosted Telegram uploader using **MadelineProto with a bot token** (MTProto, no phone
or user session). It bypasses the Bot API's 50 MB upload limit and can send files up to the
MTProto bot ceiling of **2 GB**.

Input paths:

- media sent or forwarded to the bot
- direct HTTP(S) URL
- YouTube URL via `yt-dlp`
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
| Public URL | `https://tg.example.com/tg/` |
| Gitea repository | `http://GITEA-HOST:3000/OWNER/tg-uploader` |
| Project root | `/opt/tg-uploader` |
| Runtime root | `/home/tgapp/.tgapp` (`0700`, outside docroot) |
| Docker deployment | `Dockerfile`, `docker-compose.yml`, `docker/`, `Makefile`; added 2026-12-06, not started at last check |
| Docker runtime | `./data` bind-mounted to `/data`; web and worker containers share it |
| Telegram bot | `@your_bot` (public username; token is in runtime `.env`) |
| Web PHP | PHP 8.3.37 FPM, custom pool `tg.example.com` running as `tgapp` |
| CLI PHP | PHP 8.4.28 |
| nginx | 1.30.8 |
| ffmpeg / ffprobe | 7.1.5 |
| yt-dlp | 2026.12.06 at `/home/tgapp/.tgapp/bin/yt-dlp` |
| Composer | 2.8.10 |
| Queue at last check | test history only; no pending jobs |
| Watcher | disabled (`WATCH_DIRS` empty) |
| Targets | two private channels configured in `TARGET_CHANNELS`; titles cached in SQLite |
| Codec defaults | `AUTO_REMUX=true`, `AUTO_TRANSCODE=true` |
| Service | `deploy/tgapp.service`; at last check **not installed** and a temporary `php bin/daemon.php` was running |
| Health at last check | `php bin/check.php` → `0 failure(s), 0 warning(s)` |

The web/FPM pool runs as **`tgapp`**, not `www-data`, in this deployment. That is why the
project and runtime directories can be group-private. On a rebuild, either keep that pool
user or grant the web user read access to the project and write access to the runtime
directories.

In Docker mode there are two containers from the same image: `web` runs nginx + PHP-FPM and
`worker` runs `bin/daemon.php`. Both mount `./data` at `/data`, and the entrypoint runs the
app as the owner of that directory (or `PUID`/`PGID` when set). Container paths are injected
as environment variables, so an existing host `.env` does not need its path values rewritten.

## 3. Architecture / data flow

```text
Browser / API / Telegram bot / CLI / watched folder
                    |
                    v
          SQLite queue (jobs, uploads)
                    |
       Bot cron tick every 2 seconds
                    |
                    v
            UploadService
       /          |           \
 SourceResolver  MediaProbe   MadelineProto
 (local/web/url/  (ffprobe,   (sendVideo,
  youtube/telegram) remux,     sendDocument,
                    transcode, sendGif)
                    thumb)
                    |
                    v
        Telegram target channel(s)/group(s)
                    |
                    v
       jobs.file_id + jobs.message_id
```

The daemon is both the Telegram update handler and the queue worker. There is **no separate
worker process**.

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

```bash
php bin/setup.php
chmod 700 /home/tgapp/.tgapp
chmod 600 /home/tgapp/.tgapp/.env /home/tgapp/.tgapp/SECRETS.txt
```

`bin/setup.php` is safe to re-run: it does **not** overwrite an existing `.env`.

It creates:

```text
/home/tgapp/.tgapp/
├── .env
├── SECRETS.txt
├── sessions/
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
ADMIN_IDS=...
DEFAULT_TARGET=-100...          # or @channel; comma-separated for several
TARGET_CHANNELS=-100...,-100... # channels shown in the web picker
WEB_PASSWORD=                   # optional plaintext login password (wins over the hash)
WEB_PASSWORD_HASH=...
API_TOKEN=...
APP_URL=https://tg.example.com/tg
TGAPP_RUNTIME=/home/tgapp/.tgapp
SESSION_PATH=/home/tgapp/.tgapp/sessions/bot.madeline
DB_PATH=/home/tgapp/.tgapp/db/queue.sqlite
MAX_FILE_BYTES=2147483648
YTDLP_BIN=/home/tgapp/.tgapp/bin/yt-dlp
```

Important: `API_ID`/`API_HASH` identify the MTProto **application**, not a phone account.
The bot token is the only Telegram login used.

To find your Telegram user ID, start the bot and send `/id`, then put the reported
`sender_id` in `ADMIN_IDS`. If `ADMIN_IDS` is empty, even `/id` is rejected.

### 4.5 Install/update standalone yt-dlp

The distro package is often too old. Use a current standalone binary:

```bash
mkdir -p /home/tgapp/.tgapp/bin
curl -fL https://github.com/yt-dlp/yt-dlp/releases/latest/download/yt-dlp \
  -o /home/tgapp/.tgapp/bin/yt-dlp
chmod 755 /home/tgapp/.tgapp/bin/yt-dlp
/home/tgapp/.tgapp/bin/yt-dlp --version
```

Set `YTDLP_BIN` to that path. For age/region-restricted videos, set `YTDLP_COOKIES` to a
Netscape-format cookie file.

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

```bash
cd /opt/tg-uploader
sudo cp deploy/tgapp.service /etc/systemd/system/tgapp.service
sudo systemctl daemon-reload
sudo systemctl enable --now tgapp
sudo systemctl status tgapp --no-pager
php bin/check.php
```

Do not run the temporary daemon and the systemd service at the same time.

The unit uses:

- `User=tgapp`, `Group=tgapp`
- `WorkingDirectory=/opt/tg-uploader`
- `Environment=TGAPP_RUNTIME=/home/tgapp/.tgapp`
- `ExecStart=/usr/bin/php .../bin/daemon.php`
- `ProtectHome=read-only` with `ReadWritePaths=/home/tgapp/.tgapp`

If you move the runtime directory, update both `TGAPP_RUNTIME` and `ReadWritePaths`.

### 4.8 nginx / PHP-FPM

The app currently works **without a front-controller rewrite** by using query-string routes:

```text
https://tg.example.com/tg/
https://tg.example.com/tg/index.php?r=%2Flogin
https://tg.example.com/tg/index.php?r=%2Fapi%2Fv1%2Fhealth
```

The site's existing nginx config does not rewrite every `/tg/<path>` to `index.php`, so keep
using the `?r=...` links unless you install the optional snippet.

Optional pretty routes:

```bash
sudo cp deploy/nginx-tg.conf /etc/nginx/snippets/tgapp.conf
# Include inside the tg.example.com server { ... } block:
#   include /etc/nginx/snippets/tgapp.conf;
sudo nginx -t
sudo systemctl reload nginx
```

The snippet also denies direct access to `/tg/bin/`, `/tg/src/`, `/tg/bot/`,
`/tg/vendor/`, `/tg/deploy/`, and `/tg/docs/`. Keep those denials.

Browser uploads are sent in `WEB_CHUNK_SIZE` chunks (default **1 MiB**). Ensure nginx's
`client_max_body_size` is at least that size; `2m` is safer than the default `1m`. If nginx
returns **413**, lower `WEB_CHUNK_SIZE` (for example `524288`) or raise
`client_max_body_size`.

### 4.9 Smoke tests

```bash
# Unauthenticated health
curl -fsS 'https://tg.example.com/tg/index.php?r=%2Fhealth'

# Authenticated API health
TOKEN=$(awk '/^API token:/ {print $3}' /home/tgapp/.tgapp/SECRETS.txt)
BASE='https://tg.example.com/tg/index.php'
curl -fsS -H "Authorization: Bearer $TOKEN" "$BASE?r=%2Fapi%2Fv1%2Fhealth"

# CLI queue test against a private test channel
cd /opt/tg-uploader
php bin/enqueue.php --source /home/tgapp/test.mp4 --target '<chat_id>' --wait
```

### 4.10 Docker deployment

Files added for Docker:

- `Dockerfile` — multi-stage image (`composer:2` vendor stage + `php:8.3-fpm-bookworm` runtime)
- `docker-compose.yml` — `web` (nginx + PHP-FPM) and `worker` (MadelineProto daemon) services
- `docker/nginx.conf` — serves the app at `/tg/`, supports pretty and `?r=` routes
- `docker/php.ini` — container PHP defaults
- `docker/supervisord.conf` — web container process manager
- `docker/entrypoint.sh` — runtime dir/setup/bootstrap; worker waits for Telegram credentials
- `.dockerignore` — excludes secrets/runtime/vendor/docs from build context
- `Makefile` — common Compose wrappers
- `data/.gitkeep` — bind-mount target; real runtime files are ignored

Quick start:

```bash
cd /opt/tg-uploader
mkdir -p data
WEB_PASSWORD='choose-a-strong-password' docker compose up -d --build
# Without WEB_PASSWORD, read the generated password:
cat data/SECRETS.txt
nano data/.env   # set API_ID, API_HASH, BOT_TOKEN, ADMIN_IDS, DEFAULT_TARGET, TARGET_CHANNELS, APP_URL
docker compose restart
docker compose exec -u www-data web php bin/check.php
```

Docker notes:

- Set the web login password with the `WEB_PASSWORD` environment variable (for example in
  `docker-compose.yml`, CasaOS, or a local `.env`). It takes precedence over
  `WEB_PASSWORD_HASH`, so no generated password is required.
- The web container listens on `8080` by default (`TGAPP_PORT` overrides it).
- `./data` is mounted as `/data` in both containers. The entrypoint runs as the owner of
  `./data`; if Docker created it as root, run `sudo chown -R "$(id -u):$(id -g)" data`.
- The image sets container runtime paths via environment variables, so a copied host `.env`
  keeps working without path edits.
- The worker waits until Telegram credentials are configured, then starts `bin/daemon.php`.
- Do not run the host `tgapp` service and the Docker worker at the same time.
- For watched/local files, mount the host folder into both containers (for example
  `/srv/media:/watch:ro`) and set `ALLOWED_LOCAL_ROOTS=/data,/watch`, `WATCH_DIRS=/watch`.
- If this host user cannot access the Docker socket, add them to the `docker` group and
  re-login, or run Compose with `sudo`.

Then verify:

1. Web login at `https://tg.example.com/tg/`.
2. Bot: send `/start`, `/id`, `/target`, then a small video/document.
3. Telegram target channel receives the media.
4. `file_id` appears in the panel/API after the job reaches `done`.
5. `php bin/check.php` reports a fresh daemon heartbeat.

## 5. Runtime files and what to back up

```text
/home/tgapp/.tgapp/
├── .env                  # credentials/config, 0600
├── SECRETS.txt           # web password + API token, 0600
├── sessions/
│   └── bot.madeline/     # MadelineProto bot session (directory)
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
├── downloads/            # URL/YouTube/web assembled files
├── web-sessions/         # PHP session files
└── watch-state.json      # watcher de-duplication state (if watcher used)
```

To migrate safely, stop the daemon first so SQLite WAL is not being written:

```bash
sudo systemctl stop tgapp 2>/dev/null || true
pkill -f '^php bin/daemon.php$' || true
rsync -a /home/tgapp/.tgapp/ /backup/tgapp-runtime/
```

Minimum backup for a rebuild: `.env`, `sessions/`, `db/`, `watch-state.json` if used, and the
standalone `bin/yt-dlp`. `SECRETS.txt` is useful until the password/token is stored elsewhere.

The Telegram session is recoverable with `BOT_TOKEN`; no phone login is needed. If you lose
the session, run `bin/login.php` again.

## 6. Code map

| Path | Purpose |
| --- | --- |
| `index.php` | Web front controller; bootstraps config/database and runs `Web\App` |
| `bot/Bot.php` | MadelineProto event handler, admin commands, 2-second queue cron, watcher, heartbeat, pruning |
| `bot/UploadService.php` | Job processing: target resolution, Telegram re-send, source processing, probe/remux/transcode, upload |
| `src/Config.php` | `.env` loading, runtime paths, validation helpers, watcher settings |
| `src/Database.php` | SQLite connection, WAL/busy timeout, schema migrations v1–v3 |
| `src/Queue.php` | Job/upload/target queue, claim transaction, retry/cancel, stats, public job shape |
| `src/TargetRegistry.php` | Resolves channel titles through Bot API `getChat`; fills the web picker |
| `src/SourceResolver.php` | Resolves local, web, URL, YouTube, and Telegram sources |
| `src/MediaProbe.php` | ffprobe metadata, compatibility rules, thumbnail, remux, transcode, MIME detection |
| `src/Util.php` | JSON/HTML escaping, URL validation, SSRF guard, async download, async process runner |
| `src/Web/App.php` | Web login/session/CSRF, dashboard, internal web API, `/api/v1`, chunked uploads |
| `assets/app.js` | Dashboard polling, chunked upload client, URL form, channel picker, cancel/retry |
| `assets/app.css` | Dashboard styling |
| `bin/setup.php` | Creates runtime directories, `.env`, `SECRETS.txt` |
| `bin/check.php` | Environment/database/session/daemon health check |
| `bin/daemon.php` | MadelineProto bot daemon entrypoint (systemd target) |
| `bin/login.php` | Bot-token login/session verification |
| `bin/enqueue.php` | CLI job queueing (`local`, `url`, `youtube`) |
| `bin/targets.php` | Refreshes the web channel picker cache without restarting the daemon |
| `bin/hash-password.php` | Generates and optionally writes `WEB_PASSWORD_HASH` |
| `deploy/tgapp.service` | systemd unit |
| `deploy/nginx-tg.conf` | Optional nginx pretty-route snippet and internal-dir denials |
| `docs/API.md` | Full HTTP API reference and curl examples |
| `.env.example` | Canonical config template |

## 7. Configuration notes

| Variable | Default / note |
| --- | --- |
| `APP_URL` | `https://tg.example.com/tg`; controls base path and cookie path |
| `TGAPP_RUNTIME` | `/home/tgapp/.tgapp`; must be the same for web and CLI |
| `MAX_FILE_BYTES` | `2147483648` (2 GB); keep at/below the MTProto bot ceiling |
| `WEB_CHUNK_SIZE` | `1048576` (1 MiB); capped at 16 MiB by `Config` |
| `UPLOAD_PARALLEL_CHUNKS` | `8` |
| `DOWNLOAD_PARALLEL_CHUNKS` | `4` |
| `MAX_CONCURRENT_JOBS` | `1` is safest; capped at 4 |
| `MAX_QUEUE` | `500`; full queue returns HTTP 429 |
| `AUTO_REMUX` | `true`; cheap stream copy into MP4 |
| `AUTO_TRANSCODE` | `true`; H.264/AAC transcode keeps incompatible video playable (CPU-heavy) |
| `SPLIT_LARGE` | `false`; **currently not implemented** |
| `KEEP_SOURCES` | `false`; if false, downloaded/web temp files are deleted after job completion |
| `ALLOW_YOUTUBE` | `true` |
| `ALLOW_PRIVATE_URLS` | `false`; keep false on an untrusted host (SSRF protection) |
| `TARGET_CHANNELS` | comma/space-separated channel IDs or `@usernames` shown in the web picker; titles come from Bot API `getChat` |
| `WEB_PASSWORD` | optional plaintext login password; convenient as a Docker/Compose variable and takes precedence over `WEB_PASSWORD_HASH` |
| `WEB_PASSWORD_HASH` | generated hash used when `WEB_PASSWORD` is empty |
| `ALLOWED_LOCAL_ROOTS` | `/home/tgapp`; local/watch/CLI paths must resolve inside this |
| `YTDLP_BIN` | use `/home/tgapp/.tgapp/bin/yt-dlp`, not the distro binary |
| `YTDLP_COOKIES` | optional Netscape cookie file for age/region-restricted videos |
| `WATCH_DIRS` | empty disables the watcher |
| `WATCH_TARGET` | falls back to `DEFAULT_TARGET` |
| `WATCH_STABLE_SECONDS` | `30`; avoids picking up partially copied files |
| `WATCH_RECURSIVE` | `false` |
| `WATCH_EXTENSIONS` | common video/audio/image/PDF/ZIP list; `*` accepts everything |
| `JOB_RETENTION_DAYS` | `30`; terminal jobs pruned hourly |
| `UPLOAD_RETENTION_HOURS` | `24`; abandoned chunk uploads pruned |

After changing `.env`, restart the daemon. PHP-FPM reads `.env` per request, so web-side
settings usually take effect without an FPM restart.

## 8. Database schema (v3)

SQLite file: `/home/tgapp/.tgapp/db/queue.sqlite`

| Table | Purpose |
| --- | --- |
| `jobs` | one upload job; status, source, one or more targets, progress, file metadata, `file_id`, retry state, informational `note` (codec/remux/transcode/fallback reason) |
| `chat_settings` | per-chat default target(s) set by `/target` |
| `targets` | channel picker cache: `peer_id`, resolved `title`, optional `username`, `updated_at` |
| `uploads` | in-progress browser/API chunk upload sessions |
| `login_attempts` | web login rate limiting by IP |
| `meta` | daemon heartbeat and PID |

Job statuses:

`queued` → `starting` → `downloading`/`probing` → `uploading` → `done`
with `failed` or `canceled` as terminal outcomes.

`Queue::claim()` uses `BEGIN IMMEDIATE` and updates the row only if it is still `queued`, so
multiple web requests are safe, but only one daemon should run.

Schema versions: v1 is the initial schema; v2 adds `jobs.note`; v3 adds the `targets` channel
picker cache (`PRAGMA user_version = 3`). If you add columns/tables, add a new migration step
instead of editing the initial schema only.

Useful inspection commands:

```bash
sqlite3 /home/tgapp/.tgapp/db/queue.sqlite \
  'select id,status,source_type,file_name,progress,error from jobs order by id desc limit 10;'

sqlite3 /home/tgapp/.tgapp/db/queue.sqlite \
  'select key,value from meta;'
```

## 9. Bot commands

All commands are restricted to `ADMIN_IDS`.

| Command | Action |
| --- | --- |
| `/target <name\|id>[, ...]` | Set one or more targets for this chat; `/target` alone shows current |
| `/channels` or `/targets` | Refresh/list known channels with titles and IDs |
| `/upload <url> \| <caption>` | Queue direct URL/YouTube link |
| `/upload --document <url> \| <caption>` | Force document |
| `/queue` or `/jobs` | Show ten most recent jobs |
| `/status <id>` | Show one job |
| `/cancel <id>` | Cancel a queued/running job |
| `/retry <id>` | Retry a failed/canceled job |
| `/id` | Show chat, sender, message IDs |
| `/help` | Help text |

Sending/forwarding a video, GIF, round video, or document queues it. The media caption becomes
the Telegram caption.

Targets can be `@username`, a numeric ID such as `-100...`, or a `t.me` link; the bot
normalizes common forms. Multiple targets are comma/space separated. The bot must be a
member/admin of every target and, for channels, have "Post messages" permission. Numeric IDs
are the most reliable for private channels; the web panel resolves and displays titles.

## 10. HTTP API and web routes

Base pattern:

```text
https://tg.example.com/tg/index.php?r=<url-encoded-route>
```

Examples:

```text
/tg/index.php?r=%2Flogin
/tg/index.php?r=%2Fapi%2Fv1%2Fhealth
/tg/index.php?r=%2Fapi%2Fv1%2Fjobs%2F42
```

### `/api/v1` (Bearer token)

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/health` | unauthenticated minimal health |
| `GET` | `/api/v1/health` | authenticated health, tools, queue, config |
| `POST` | `/api/v1/jobs` | queue URL/YouTube job |
| `GET` | `/api/v1/jobs` | list jobs (`limit`, `offset`, `status`) |
| `GET` | `/api/v1/jobs/<id>` | job details |
| `GET` | `/api/v1/jobs/<id>/wait` | long-poll up to ~55s |
| `POST` | `/api/v1/jobs/<id>/cancel` | cancel job |
| `GET` | `/api/v1/targets` | cached channel titles for the web picker |
| `POST` | `/api/v1/uploads` | initialize chunked upload |
| `PUT` | `/api/v1/uploads/<id>/<index>` | upload raw chunk |
| `POST` | `/api/v1/uploads/<id>/complete` | assemble and queue |
| `DELETE` | `/api/v1/uploads/<id>` | discard upload |

Authentication: `Authorization: Bearer <API_TOKEN>` or `X-API-Token`.

### Internal web API (session + CSRF)

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/api/me` | auth state + CSRF token |
| `GET` | `/api/stats` | stats/daemon/config |
| `GET` | `/api/targets` | cached channel titles/default target |
| `GET` | `/api/jobs` | list jobs |
| `POST` | `/api/jobs` | queue URL job |
| `GET` | `/api/jobs/<id>` | job details |
| `POST` | `/api/jobs/<id>/cancel` | cancel |
| `POST` | `/api/jobs/<id>/retry` | retry |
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
pre-existing `file_id`**; forwarding media to the bot is the supported re-send path.

## 11. Non-obvious implementation decisions and past fixes

Keep these when rebuilding or refactoring:

- **Bot token only.** MadelineProto logs in with `BOT_TOKEN`; no phone/user session.
- **Telegram re-send uses an explicit `inputDocument`.** MadelineProto's high-level
  `BotApiFileId` path produced `MEDIA_INVALID`. `UploadService::sendTelegramFileId()` decodes
  the Bot API file ID and sends `messages.sendMedia` with `inputDocument`. The re-sent media is
  a document, not a video.
- **No front-controller rewrite.** The app uses `?r=%2F...` routes so it works with the
  existing nginx. All generated links use `rawurlencode()`.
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
- **`SPLIT_LARGE` is loaded but not implemented.** Do not promise >2 GB splitting.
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
- **The web session cookie path** is `APP_URL`'s path (`/tg`). Changing `APP_URL` changes the
  cookie path and generated links.

## 12. Troubleshooting matrix

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| Panel shows the parent site's page | nginx does not rewrite `/tg/<path>` | Use `?r=...` links or install `deploy/nginx-tg.conf` |
| Browser upload 413 | chunk > nginx `client_max_body_size` | Lower `WEB_CHUNK_SIZE` to `524288` or raise nginx limit |
| Login always fails | wrong `WEB_PASSWORD_HASH`, cookie path, or FPM cannot write session dir | Reset with `php bin/hash-password.php 'new-password' --write`; check `APP_URL` and `web-sessions` permissions |
| Login rate-limited | 8 failed attempts per IP in 15 min | Wait, or clear `login_attempts` for your IP |
| Bot rejects everyone | `ADMIN_IDS` empty or wrong numeric ID | Send `/id`, add `sender_id` to `ADMIN_IDS`, restart |
| `No target configured` | `DEFAULT_TARGET` empty and no `/target` | Set `DEFAULT_TARGET` or `/target @channel` |
| `Cannot resolve target` | bot not admin/member, wrong ID, or private invite link | Add bot as admin with post permission; prefer numeric `-100...` |
| Web channel picker is empty | `TARGET_CHANNELS` empty, Bot API unreachable, or targets table not refreshed | Set `TARGET_CHANNELS`, run `php bin/targets.php` or bot `/channels` |
| Job sent twice after retry | multi-target partial failure then retried | Check the job `error`/`note`; remove already-delivered targets before retry |
| `MEDIA_INVALID` on re-send | expired `file_reference` or high-level `BotApiFileId` path | Keep `inputDocument` path; re-fetch/forward the media again |
| Video arrives as a document | codec/container not Telegram-compatible (often AV1/VP9/Opus from YouTube) | Keep `AUTO_REMUX=true` and `AUTO_TRANSCODE=true`; `yt-dlp` now prefers H.264/AAC; the job `note`/panel explains the fallback |
| YouTube fails | outdated `yt-dlp`, missing cookies, region/age restriction | Update standalone `yt-dlp`; set `YTDLP_COOKIES` |
| Daemon offline in panel | service stopped, session lock, or stale heartbeat | `systemctl status tgapp`; check logs; ensure no second daemon |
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
# systemd
journalctl -u tgapp -f
journalctl -u tgapp -n 100 --no-pager

# app logs
tail -f /home/tgapp/.tgapp/logs/daemon.log
tail -f /home/tgapp/.tgapp/logs/bot.log
tail -f /home/tgapp/.tgapp/logs/worker.log
tail -f /home/tgapp/.tgapp/logs/web.log

# health
php bin/check.php
curl -fsS 'https://tg.example.com/tg/index.php?r=%2Fhealth'
```

Important: `/home/tgapp/.tgapp/logs/daemon.out` only exists for the temporary
`nohup` daemon. The systemd unit logs to the journal.

## 14. Security / operations checklist

- [ ] `/home/tgapp/.tgapp` is `0700`; `.env` and `SECRETS.txt` are `0600`.
- [ ] `SECRETS.txt` is deleted after the password/token is stored in a password manager.
- [ ] `ALLOW_PRIVATE_URLS=false` unless the host is fully trusted.
- [ ] `ALLOWED_LOCAL_ROOTS` is as narrow as practical.
- [ ] nginx denies `/tg/bin/`, `/tg/src/`, `/tg/bot/`, `/tg/vendor/`, `/tg/deploy/`, `/tg/docs/`.
- [ ] Only one daemon uses the MadelineProto session.
- [ ] `API_TOKEN` is rotated if it leaks.
- [ ] `WEB_PASSWORD_HASH` is regenerated with `bin/hash-password.php` if it leaks.
- [ ] Backups include `.env`, session, SQLite DB, and `watch-state.json` if used.
- [ ] `yt-dlp` is updated when YouTube extraction breaks.

## 15. Rebuild verification checklist

- [ ] `composer install` succeeds with PHP 8.3+ 64-bit.
- [ ] `php bin/check.php` reports `0 failure(s), 0 warning(s)`.
- [ ] `php bin/login.php` logs in as the bot.
- [ ] `systemctl is-active tgapp` returns `active`.
- [ ] `/health` returns `ok: true` and a fresh daemon heartbeat.
- [ ] `/api/v1/health` works with the Bearer token.
- [ ] Web login works at `https://tg.example.com/tg/`.
- [ ] Small browser upload completes and returns a `file_id`.
- [ ] Bot `/start`, `/id`, `/target`, `/channels` work.
- [ ] Web picker shows channel titles rather than numeric IDs.
- [ ] Selecting two channels sends one media item to both.
- [ ] Forwarded/sent media is re-sent to the target.
- [ ] URL and YouTube jobs complete.
- [ ] Failed job can be retried and canceled.
- [ ] Watch a test folder queues a stable new file exactly once.
- [ ] Target channel actually contains the uploaded media.
- [ ] Queue is empty or intentionally clean after smoke tests.
