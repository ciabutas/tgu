# TG Uploader

A self-hosted Telegram uploader built on [MadelineProto](https://docs.madelineproto.xyz/).

It logs in with a **bot token** (no phone/user session), so MTProto bot uploads can be up to
**2 GB** instead of the Bot API's 50 MB limit. Files are sent with `sendVideo`,
`sendDocument`, or `sendGif`, and the resulting Bot API `file_id` is stored and shown in the
web panel/API. The dashboard's **download** button next to a finished job's `file_id` fetches
the file back from Telegram through the worker (so files over the Bot API's 20 MB download cap
work too) and downloads it in the browser; the staged copy is deleted after serving. The owner-only
**Channels** page (`/channels`) lists channels the bot can see (with links to the channels
themselves); picking one opens a modal with its recent media posts — loaded by the worker
over MTProto, with a preview thumbnail for videos. Each channel's **Browse posts** control is
a real link to `/channels/<peer_id>`: a plain click opens the modal, a modified click
(new tab or window) opens the same URL in a new tab, and opening such a link reopens that
channel's modal. The URL updates when the modal opens or closes, so Back/Forward and shared
links work. The old `/repost` URL redirects (303) to `/channels` and keeps its query string.
Telegram users (not the owner) keep `/channels` for their own **My channels** page. Posts can be ticked several at once (Shift+click selects a range) and
re-posted to one or more other channels (picked in the modal's left pane) instantly by their
stored `file_id`, with no re-upload. With no destination selected, a re-post goes to the source
channel itself. The **Re-upload** button instead downloads selected posts in the worker and
uploads them fresh back into the same channel (so Telegram generates a preview thumbnail), then
deletes the originals. The modal footer (**Re-upload** / **Re-post selected post**) stays pinned
at the bottom while the posts list scrolls; scrolling to the bottom reveals a **Load more**
button that fetches the next 50 older posts.

## Features

- Large uploads through MTProto (up to the 2 GB bot ceiling).
- Five input paths:
  - send or forward a video, audio file, GIF, or document to the bot in its private chat
  - queue a direct HTTP(S) URL
  - queue a page supported by `yt-dlp` (YouTube, Vimeo, TikTok, X, and many other sites)
  - upload from the browser with chunked requests
  - watch one or more local folders and queue new files automatically
- Queue stored in SQLite, with retries, cancellation, stale-job recovery, and progress.
- Optional automatic MP4 remux and optional H.264/AAC transcode.
- Web panel with password login, CSRF protection, a live queue, and a channel picker.
- Optional multi-user access via Telegram phone login: the owner approves/suspends users,
  users see only their own jobs and channels where they are Telegram admins, and uploads use
  the shared bot token.
- Optional Google and MetaMask sign-in for linked Telegram users.
- Send one job to several channels at once; the worker resolves/downloads the source only once.
- Bearer-token HTTP API for automation.
- Telegram bot commands for targeting, queueing, status, cancel, and retry.
- Docker deployment with separate web and worker containers sharing a `/data` volume.
- Bot data lives outside the document root in `/home/tgapp/.tgapp/` (host) or `/data`
  (Docker), mode `0700`.

## Requirements

Docker is the recommended path. The image includes PHP 8.3, nginx, PHP-FPM, ffmpeg,
yt-dlp, and all required extensions.

- Docker Engine with the Compose plugin.
- A Telegram bot token and MTProto API credentials:
  - `API_ID` and `API_HASH` from <https://my.telegram.org/apps>
  - `BOT_TOKEN` from [@BotFather](https://t.me/BotFather)
- The bot must be a member/admin of each target channel or group. A channel needs "Post
  messages" permission for the bot.

For a non-Docker install you also need PHP **8.3+** with `pdo_sqlite`, `sqlite3`,
`fileinfo`, `mbstring`, and `curl`; `gmp` is recommended. Composer, `ffmpeg`/`ffprobe`,
`yt-dlp`, and a web server with PHP-FPM are also required. Install yt-dlp from PyPI with
the extras that enable TLS impersonation (helps with YouTube bot checks):

```bash
pip install "yt-dlp[default,curl-cffi]"
```

The current host deployment is nginx + PHP 8.3; examples below use the domain root, but a
`/tg` subpath is also supported. In Docker,
yt-dlp is installed the same way in a venv (`/opt/yt-dlp`, pinned by `YTDLP_VERSION`).

`API_ID`/`API_HASH` identify the application (not a phone account). The daemon still
authenticates only as the bot, so no phone number or user login is needed.

## Docker quick start (recommended)

```bash
cd /opt/tg-uploader

# Keep ./data owned by your user. The entrypoint runs the app as that owner.
mkdir -p data

# Choose the web panel password (do not commit it). This can also be set in
# data/.env later; the Docker variable takes precedence over WEB_PASSWORD_HASH.
export WEB_PASSWORD='choose-a-strong-password'

# Optional: provide the Telegram credentials right away (empty/unset by
# default in docker-compose.yml). When all three are set, they are synced
# into data/.env at container startup and the initial Setup wizard can be
# skipped; ADMIN_IDS can still be added later in Setup. Non-empty
# environment values take precedence over data/.env.
export API_ID='12345678'
export API_HASH='0123456789abcdef0123456789abcdef'
export BOT_TOKEN='123456789:ABCdef...'

# Build and start the web and worker containers.
docker compose up -d --build
# or: make up
```

The first start creates `data/.env`, `data/SECRETS.txt`, the SQLite database, and the
Telegram session directory. If `WEB_PASSWORD` is set, no generated password is needed.
Otherwise read the generated credentials:

```bash
cat data/SECRETS.txt
```

Edit the runtime settings:

```bash
nano data/.env
```

Required values are `API_ID`, `API_HASH`, `BOT_TOKEN`, and `ADMIN_IDS` (the
first three may come from the environment variables above instead of this
file). Set
`DEFAULT_TARGET` if you do not want to choose a target per job. Set `TARGET_CHANNELS` to the
channels that should appear in the web picker (private channels use their numeric `-100...`
IDs; titles are resolved automatically). Set `APP_URL` to the public URL when running behind
a reverse proxy, for example `https://tg.example.com` (or `https://tg.example.com/tg` for a
subpath deployment).

Apply the settings and check the containers:

```bash
docker compose restart
docker compose ps
docker compose exec -u www-data web php bin/check.php
# or: make restart && make check
```

Open <http://SERVER-IP:8080/> (or the CasaOS port) and complete the **Setup** page in the
web UI. It asks for `API_ID`, `API_HASH`, `BOT_TOKEN`, `ADMIN_IDS`, and optional targets, then
saves them to `.env` for you. The worker waits until the credentials are present, then starts
the MadelineProto daemon automatically (no manual restart needed). If `API_ID`, `API_HASH`
and `BOT_TOKEN` were already provided as environment variables, Telegram counts as
configured and the wizard is skipped automatically — you only still need `ADMIN_IDS`
(and optional targets), which **Setup** in the dashboard nav can set later.

Logs and common operations:

```bash
docker compose logs -f --tail=100
# or: make logs
# or: make web-logs / make worker-logs

make restart          # restart web + worker after config changes
make password         # generate and save a new web password
make shell            # shell inside the web container
make down             # stop and remove the containers
```

The `make` targets are convenience wrappers around `docker compose`. `make up` creates
`./data` and rebuilds before starting.

### Docker data and permissions

The `./data` directory is bind-mounted to `/data` in both containers. The entrypoint uses the
owner of `./data` as the runtime UID/GID, so a directory created by your normal user stays
editable without `sudo`. If Docker created `./data` as root, fix it once:

```bash
sudo chown -R "$(id -u):$(id -g)" data
docker compose restart
```

You can also override the runtime UID/GID explicitly:

```bash
PUID=1000 PGID=1000 docker compose up -d
```

Do not run the host daemon and the Docker worker against the same bot at the same time. Stop
the systemd service or the temporary CLI daemon before switching to Docker.

### CasaOS (custom app)

The prebuilt multi-arch image is published to GHCR as `ghcr.io/ciabutas/tgu:latest` by the
GitHub Actions workflow. No local build is required.

1. In CasaOS open **App Store → Custom Install → Import Docker Compose** and paste
   [`deploy/casaos-compose.yml`](deploy/casaos-compose.yml).
2. (Recommended) Set `WEB_PASSWORD` in the **web** service environment variables.
   The worker does not use it. Optionally also fill `API_ID`, `API_HASH` and
   `BOT_TOKEN` in the **web** service only (empty by default) — when all
   three are set, the web entrypoint syncs them into the shared
   `data/.env` at startup and the initial Setup wizard can be skipped; the
   worker reads its credentials from that `.env` file, so it needs no copies.
   The worker's only settings are `PUID` and `PGID`, which must match.
3. Start/install the app.

Keep `PUID` and `PGID` the same in both services. They must match, because both
containers write to the same `/data` folder. The compose file does not set
`TGAPP_RUNTIME`; the image always uses `/data`.

A new image does not replace a running CasaOS app by itself. To get a new build:

```bash
docker pull ghcr.io/ciabutas/tgu:latest
docker rm -f tg-uploader-web tg-uploader-worker
```

Then open the app in CasaOS and press Start (or install it again with the same
compose file). The data stays in `/DATA/AppData/tg-uploader/data`. To check what
the container runs, compare `docker inspect -f '{{.Image}}' tg-uploader-worker`
with the digest shown at the end of the GitHub Actions run.

4. Open `http://<casaos-ip>:8035/` and sign in (use the password you set, or the generated one
   from `/DATA/AppData/tg-uploader/data/SECRETS.txt`).
5. Unless `API_ID`, `API_HASH` and `BOT_TOKEN` were all filled in as
   environment variables in step 2 (then Telegram is already configured and
   this step is skipped), the web UI opens the **Setup** wizard. Enter:
   - `API_ID` and `API_HASH` from <https://my.telegram.org/apps>
   - `BOT_TOKEN` from @BotFather
   - `ADMIN_IDS` (your Telegram numeric user ID; send `/id` to the bot after it starts)
   - optional `DEFAULT_TARGET` / `TARGET_CHANNELS` (channel `@username` or `-100...` ID)

   If the credentials came from the environment, only `ADMIN_IDS` and the
   optional targets still need attention — open **Setup** from the dashboard
   nav anytime (it shows the env-provided values).
6. Click **Save setup** (when using the wizard). The worker picks up the
   credentials automatically; the daemon should go online within ~10 seconds.

> Updating from an older image that served the app at `/tg/`? Edit
> `/DATA/AppData/tg-uploader/data/.env` and change
> `APP_URL=http://localhost:8080/tg` to `APP_URL=http://localhost:8080` (or your
> real root URL), then restart. Without that change the app would still generate
> `/tg/...` links while the new container serves assets from `/`.

Other people can click **sign in with Telegram** on the login page (unless
`ALLOW_TELEGRAM_SIGNUP=false`). They complete the normal Telegram phone/code/2FA flow; new
accounts start as `pending` and stay signed in on a limited **Profile** page with a
**Waiting for approval** banner until the owner approves them in **Users**. While pending (or
suspended) they can only link/unlink Google or MetaMask and delete their account; the rest of the panel is
unavailable. After approval, each user opens **My channels**, refreshes the list of channels
where they are a Telegram admin, and adds the bot as an admin to any channel they want to use.
Only bot-admin channels appear in the web picker, and jobs/uploads are scoped to that user. The
owner keeps the password login and sees all jobs.

#### Google sign-in (optional)

When `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` are both set (Setup wizard step 5,
`.env`, or Docker/CasaOS environment variables — empty by default), a signed-in Telegram
user can link a Google account from their **Profile** page; afterwards the login page offers
**Sign in with Google** and that account opens the very same user (same approval status and
channels). Linking never changes the user's status. Google login resolves the account by
Google's stable `sub` claim, so it works across
server migrations via the users export/import above. Pending and suspended users can link
or unlink Google from their Profile page even though the rest of the panel is locked. With
either credential missing, no Google screens or buttons appear at all and `/google` answers 503.

#### MetaMask sign-in

No server setup is needed for MetaMask; the button works in any browser with the MetaMask
extension. A signed-in Telegram user (including pending or suspended) links a wallet from
their **Profile** page with **Link MetaMask**. Linking asks the wallet to sign a message that
contains the current date and a random string (nonce). After linking, the login page offers
**Sign in with MetaMask**, and that wallet opens the very same user (same status and
channels). Every sign-in asks for a fresh signature of a new message with a new date and
nonce, so an old signature cannot be reused.

The flow uses two routes: `GET /metamask/nonce` returns the sign-in message as JSON and
stores a one-time challenge in the session (10 minute expiry), and `POST /metamask/callback`
receives the wallet address and signature plus the CSRF token. The server rebuilds the
exact message, recovers the signing address from the signature (EIP-191 `personal_sign`,
checked in pure PHP with the existing `phpseclib` dependency), and requires it to match.
Wallet addresses are stored lowercase. A wallet already linked to another user is rejected.
Linking never changes the user's status. Pending and suspended users can link or unlink
MetaMask from Profile even though the rest of the panel is locked; a MetaMask sign-in for
such an account lands on Profile with the status banner. With no extension installed, the
button shows a short error message.

#### Profile page and deleting your account

Telegram users get a **Profile** page (`/profile`, linked from the dashboard nav) with their
account details, the Google and MetaMask link/unlink controls, and a **Delete account** section. Deleting
requires ticking the confirmation box and permanently removes the account and everything tied
to it: profile/phone, Google and MetaMask links, channel list, all jobs (including queued/running ones),
unfinished chunk uploads, and the saved Telegram session on the server. Files on the user's
own disk are never touched. Afterwards they are signed out; signing in again creates a brand
new `pending` account that needs owner approval. Pending and suspended users stay signed in
on Profile, where they can link/unlink Google or MetaMask or delete their account but cannot use the rest
of the panel until approved. The owner's **Users** delete action removes the same data for a
user.

You do not need to edit `.env` by hand. The template uses the same `/DATA/AppData/tg-uploader/data`
volume for both containers. Do not run the host daemon or another worker with the same bot
token/session at the same time.

### Exporting/importing users (moving to a new server)

The owner **Users** page (`/users`) has **Export users (.json)** and **Import users** actions;
the same operations exist as CLI scripts (`php bin/export-users.php [--output=file]` and
`php bin/import-users.php <file.json|-> [--mode=upsert|skip]`).

The export JSON contains every Telegram account (profile, phone, **status**, timestamps),
the Google link (`google_sub`, `google_email`), the MetaMask wallet (`metamask_address`),
plus each user's channel list (`ready`/`needs_bot`). It deliberately does **not** contain
Telegram sessions or job history — identities are matched by `telegram_id` on import.
On import, a Google account or MetaMask wallet that is already linked to a different local
user is dropped from the imported entry, so it is never taken over.

Migration flow: export on the old server → set up the new server → import there → users
sign in with Telegram (phone/code) as usual. Because their imported status is preserved
(`active` stays approved, `pending`/`suspended` stay as they were), previously approved
users can log in and use their channels immediately, with no re-registration or re-approval.
Import modes: `upsert` (default) creates missing accounts and updates existing ones from
the file; `skip` leaves existing accounts untouched. Keep the export file private — it
contains phone numbers.

### Docker watched folders

Mount a media directory read-only in `docker-compose.yml`:

```yaml
    volumes:
      - ./data:/data
      - /srv/media:/watch:ro
```

Then edit `data/.env`:

```dotenv
ALLOWED_LOCAL_ROOTS=/data,/watch
WATCH_DIRS=/watch
WATCH_TARGET=-1001234567890
```

Restart the containers. Local CLI jobs can also use files under `/watch`.

### Docker behind the existing nginx

The container serves the app at the domain root. For a root deployment, keep the existing
TLS-terminating nginx and proxy `/` to the web container:

```nginx
location / {
    proxy_pass http://127.0.0.1:8080;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    client_max_body_size 2g;
}
```

Set `APP_URL=https://tg.example.com` in `data/.env`, restart, then use
<https://tg.example.com/>. The container's own nginx also accepts direct access on port `8080`.

To keep the existing `/tg/` subpath instead, proxy `/tg/` to the container and strip that
prefix with the trailing slash in `proxy_pass`. Set `APP_URL=https://tg.example.com/tg` so
generated links still include `/tg`:

```nginx
location /tg/ {
    proxy_pass http://127.0.0.1:8080/;
    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    client_max_body_size 2g;
}
```

The container's generated links follow `APP_URL`; the trailing slash in `proxy_pass` maps
`/tg/assets/...` to `/assets/...` and keeps static files working.

### Docker migration from the host install

Stop the host daemon first, then copy the runtime data:

```bash
pkill -f '^php bin/daemon.php$' || true
sudo systemctl stop tgapp 2>/dev/null || true
sudo systemctl disable tgapp 2>/dev/null || true

mkdir -p data
cp -a /home/tgapp/.tgapp/. data/
chown -R "$(id -u):$(id -g)" data
```

Container-specific paths are set by the image, so an existing host `.env` keeps working. Edit
`data/.env` for `APP_URL`, `ALLOWED_LOCAL_ROOTS`, and `WATCH_DIRS`. The Telegram session can be
recreated automatically from the bot token; no phone login is involved.

## Host quick start (without Docker)

```bash
cd /opt/tg-uploader

# Dependencies (already installed in this copy)
composer install --no-dev --optimize-autoloader

# Create runtime directories, .env, and generated password/API token.
php bin/setup.php

# Fill in Telegram credentials and access control.
# Required: API_ID, API_HASH, BOT_TOKEN, ADMIN_IDS
# Recommended: DEFAULT_TARGET
nano /home/tgapp/.tgapp/.env

# Validate the environment and database.
php bin/check.php

# Optional: verify the bot credentials/session before starting the daemon.
php bin/login.php

# Start the long-running bot/worker.
php bin/daemon.php
```

Read the generated web password and API token with:

```bash
cat /home/tgapp/.tgapp/SECRETS.txt
```

To use a plain password instead of the generated hash, set `WEB_PASSWORD` in
`/home/tgapp/.tgapp/.env` or in the process environment. When both are set,
`WEB_PASSWORD` wins. Open <https://tg.example.com/> and sign in. Change the hash-based
password at any time with:

```bash
php bin/hash-password.php 'new-password' --write
```

## Configuration

All runtime configuration is in `/home/tgapp/.tgapp/.env` (host) or `data/.env` (Docker),
mode `0600`. The full commented template is in [`.env.example`](.env.example). The Docker image
always keeps its internal runtime paths under `/data`, even if a copied host `.env` contains
host paths.

Important values:

| Variable | Purpose |
| --- | --- |
| `API_ID`, `API_HASH` | MTProto application credentials from my.telegram.org; may be supplied as Docker/Compose/CasaOS environment variables (empty by default) — non-empty values take precedence over `data/.env`, are synced into it at startup, and skip the initial Setup wizard when all three credentials are present |
| `BOT_TOKEN` | Bot token from BotFather; same environment-variable handling as `API_ID`/`API_HASH` |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET` | Optional Google sign-in via `google/auth` OAuth2. Both must be set (Docker/Compose/CasaOS env or `.env`/Setup wizard) or neither; empty disables Google entirely — no Google button or linking UI is shown. Register the redirect URI `APP_URL/google/callback` in Google Cloud Console |
| `ADMIN_IDS` | Comma-separated Telegram numeric user IDs allowed to use the bot |
| `DEFAULT_TARGET` | Fallback target(s), e.g. `@channel` or `-1001234567890`; comma-separate several |
| `TARGET_CHANNELS` | Channels shown in the web picker; IDs or `@usernames`, comma-separated |
| `WEB_PASSWORD` | Plain web login password; convenient as a Docker/Compose variable and takes precedence over `WEB_PASSWORD_HASH` |
| `WEB_PASSWORD_HASH` | Password hash generated by `bin/hash-password.php` (used when `WEB_PASSWORD` is empty) |
| `ALLOW_TELEGRAM_SIGNUP` | Enable the Telegram phone-login option in the web panel (default `true`) |
| `USER_SESSION_DIR` | Directory for per-user Telegram login sessions (default `data/user-sessions`) |
| `API_TOKEN` | Bearer token for `/api/v1` |
| `APP_URL` | Public URL; determines the cookie/route base path |
| `MAX_FILE_BYTES` | Default `2147483648` (2 GB) |
| `WEB_CHUNK_SIZE` | Browser upload chunk size; default 1 MiB |
| `AUTO_REMUX` | Remux compatible codecs into MP4 without re-encoding |
| `AUTO_TRANSCODE` | Transcode incompatible video to H.264/AAC (slow; default `true`) |
| `SPLIT_LARGE` | Split videos above `MAX_FILE_BYTES` into sequential parts (stream copy; default `true`) |
| `ALLOW_YTDLP` | Enable/disable `yt-dlp` jobs (YouTube and other supported sites); `ALLOW_YOUTUBE` is still read as a fallback |
| `ALLOWED_LOCAL_ROOTS` | Directories accepted by CLI/local/watch jobs |
| `WATCH_DIRS` | Comma/space-separated folders to watch; empty disables the watcher |
| `WATCH_TARGET` | Target for watched files; falls back to `DEFAULT_TARGET` |
| `WATCH_STABLE_SECONDS` | Wait until a file's mtime is this old before queueing (default 30) |
| `WATCH_EXTENSIONS` | Extensions accepted by the watcher (default includes common video/audio/image/archive types) |
| `MAX_CONCURRENT_JOBS` | Concurrent worker jobs (1 is safest) |

After changing `.env`, restart the daemon/worker (`docker compose restart worker` in Docker).
PHP-FPM reads `.env` per web request, so web-side settings take effect without a service
restart.

### Finding your Telegram user ID

Start a chat with your bot and send `/id`. The reply includes `sender_id`; put that number in
`ADMIN_IDS`. If `ADMIN_IDS` is empty the bot rejects everyone, including `/id`-only users, so
the first setup must add the ID manually.

### Setting the target

The **Destinations** list in the web panel shows every channel where the bot is an admin.
The worker asks Telegram for the bot chat list and checks each chat with the Bot API. Select
one or more channels in the multi-select box (Ctrl/Cmd or Shift to select more). The list
refreshes every 15 minutes and at each worker start. `TARGET_CHANNELS` and `DEFAULT_TARGET`
still work as extra hints, and chats seen in previous jobs stay in the list.

From the bot, set one or more targets for the current chat:

```text
/target @my_channel
/target -1001234567890, -1000987654321
```

`/channels` lists the known channels with their titles and IDs. Per-chat targets are saved in
SQLite. If a chat has no saved `/target`, an `/upload` command sent in a channel/group
uploads back to that same chat (plain media posts there are ignored); a private bot chat
falls back to `DEFAULT_TARGET`. Progress
and failure notices are not posted into channels/groups (the temporary queued notice is
removed when the job finishes and the original `/upload` command post is removed after a
successful upload, where the bot has delete permission); check the web panel or
logs for errors. Jobs created with two or more targets download/prepare the file once and send it to
each target. The job table displays channel titles when they are known.

### Watched folders

Set one or more directories in `WATCH_DIRS` (inside `ALLOWED_LOCAL_ROOTS`) and restart the
daemon. New files with an allowed extension are queued once their mtime is older than
`WATCH_STABLE_SECONDS`, which avoids uploading files that are still being copied. State is kept
in `/home/tgapp/.tgapp/watch-state.json` on the host, or `/data/watch-state.json` in Docker.

```dotenv
# Host
WATCH_DIRS=/home/tgapp/incoming,/home/tgapp/recordings
WATCH_TARGET=-1001234567890
WATCH_STABLE_SECONDS=30
```

For Docker, mount the media folder into the containers first, then use the container paths:

```dotenv
ALLOWED_LOCAL_ROOTS=/data,/watch
WATCH_DIRS=/watch
WATCH_TARGET=-1001234567890
WATCH_STABLE_SECONDS=30
```

The watcher does not delete or move source files. Use `WATCH_RECURSIVE=true` to scan
subdirectories, and set `WATCH_EXTENSIONS=*` to accept every file. The current allow-list is
shown in `.env.example`.

## Web routes

The app generates path-based URLs from `APP_URL`: at the domain root they look like `/login`
and `/api/v1/jobs`; under a `/tg` subpath they look like `/tg/login` and `/tg/api/v1/jobs`.
The bundled Docker nginx already rewrites these paths to the front controller.

- Panel: <https://tg.example.com/>
- Login: `https://tg.example.com/login`
- Channels (owner): `https://tg.example.com/channels` — old `/repost` links redirect here; a channel's modal opens from `/channels/<peer_id>` (old `/channels?channel=<peer_id>` links redirect there)
- Google sign-in: `/google` (callback `/google/callback`)
- MetaMask sign-in: `GET /metamask/nonce`, `POST /metamask/callback`
- Internal API: `https://tg.example.com/api/stats`
- External API root: `https://tg.example.com/api/v1`

For a host nginx install, include the snippet matching your layout and reload nginx:

```bash
# Domain root (APP_URL=https://tg.example.com)
sudo cp deploy/nginx-root.conf /etc/nginx/snippets/tgapp.conf

# Existing /tg subpath (APP_URL=https://tg.example.com/tg)
sudo cp deploy/nginx-tg.conf /etc/nginx/snippets/tgapp.conf

sudo nginx -t && sudo systemctl reload nginx
```

Both snippets keep the old `/index.php?r=...` form working, but the panel and AJAX requests now
use the clean paths. If `APP_URL` has a path (`/tg`), the generated links include it; if it has
no path, the links stay at the domain root.

## Bot usage

In the private chat with the bot, send a video, audio file, GIF, or document (or forward
one) to queue it. Media posted in channels/groups is ignored silently — it is those chats'
own content, not a queue request; use `/upload` there instead. The media caption becomes
the Telegram caption. All commands are restricted to `ADMIN_IDS`.

| Command | Description |
| --- | --- |
| `/target <name\|id>[, ...]` | Set one or more default upload targets for this chat |
| `/target` | Show the current target(s) |
| `/channels` | List known channels; refreshes the web picker |
| `/upload <url> \| <caption>` | Queue a direct URL or a `yt-dlp`-supported page |
| `/upload --document <url> \| <caption>` | Force sending as a document |
| `/queue` or `/jobs` | Show the ten most recent jobs |
| `/status <id>` | Show details for one job |
| `/cancel <id>` | Cancel a queued or running job |
| `/retry <id>` | Retry a failed or canceled job |
| `/id` | Show chat, sender, and message IDs |
| `/help` | Show help |

You can also enqueue from the command line:

```bash
php bin/enqueue.php --source /home/tgapp/video.mp4 --target @my_channel --caption "Hello"
php bin/enqueue.php --source /home/tgapp/video.mp4 --target '-1001111111111,-1002222222222'
php bin/enqueue.php --source 'https://youtu.be/XXXX' --target @my_channel
php bin/enqueue.php --source 'https://example.com/video.mp4' --type url --wait
```

## HTTP API

See [`docs/API.md`](docs/API.md) for the endpoint reference and curl examples. In short:

```bash
TOKEN=$(awk '/^API token:/ {print $3}' /home/tgapp/.tgapp/SECRETS.txt)
BASE='https://tg.example.com/api/v1'

curl -H "Authorization: Bearer $TOKEN" "$BASE/health"
```

Use `POST /api/v1/jobs` to queue a URL, or the chunked upload endpoints to send a local file
and get back a job whose `file_id` field contains the Bot API file ID after completion.
`GET /api/v1/jobs/<id>/wait` long-polls for a short time (up to ~55 seconds). `target` accepts
either a comma-separated string or a JSON array, for example
`"target": ["-1001111111111", "-1002222222222"]`. `GET /api/v1/targets` returns the cached
channel titles used by the web picker.

## Codec handling

For video jobs the worker probes the file and decides:

1. MP4/MOV with H.264/HEVC video and AAC/MP3/no audio is sent with `sendVideo`.
2. If the container is wrong but codecs are compatible, `AUTO_REMUX=true` copies the streams
   into an MP4 (`+faststart`) without re-encoding.
3. If codecs are incompatible and `AUTO_TRANSCODE=true` (the default), the file is transcoded
   to H.264/AAC. Choosing `Video` explicitly for a job also allows transcode, even when
   auto-transcode is off.
4. Otherwise it falls back to `sendDocument`; the job note explains why.
5. `gif` uses `sendGif` when the source is compatible; otherwise it degrades to a document.

For YouTube, `yt-dlp` prefers H.264/AAC MP4 streams so the result normally streams without transcoding.
Transcoding is CPU-heavy and can take a long time for large files; set
`AUTO_TRANSCODE=false` if you prefer documents for incompatible codecs.

## Deployment (systemd, host install)

For Docker, use the quick start above instead. A unit file for the non-Docker install is
provided at [`deploy/tgapp.service`](deploy/tgapp.service). If you started a temporary daemon
with `nohup`, stop it first because only one process may hold the MadelineProto session:

```bash
pkill -f '^php bin/daemon.php$' || true
sudo cp deploy/tgapp.service /etc/systemd/system/tgapp.service
sudo systemctl daemon-reload
sudo systemctl enable --now tgapp
sudo systemctl status tgapp
```

Logs:

```bash
journalctl -u tgapp -f
tail -f /home/tgapp/.tgapp/logs/{daemon,bot,worker,web}.log
```

The daemon holds the MadelineProto session. Stop `tgapp` before running
`php bin/login.php` or any other command that uses the same session file.

The bot is long-running (cron tick every 2 seconds), so a cron keepalive is not required if
systemd restarts it. A simple restart policy is already configured.

## Security notes

- Keep `/home/tgapp/.tgapp/` (host) or `data/` (Docker) outside the document root and mode
  `0700`; `.env` and `SECRETS.txt` are `0600`.
- Only administrators in `ADMIN_IDS` can control the bot. The web panel is password-only and
  uses an HttpOnly/Secure/SameSite session cookie plus CSRF tokens.
- The API requires `Authorization: Bearer <API_TOKEN>`. Rotate `API_TOKEN` in `.env` to revoke
  existing clients.
- URL downloads are checked against private/loopback/link-local/CGNAT ranges by default.
  `ALLOW_PRIVATE_URLS=true` disables that protection; do not enable it on an untrusted host.
- Local CLI jobs are restricted to `ALLOWED_LOCAL_ROOTS`.
- Delete `SECRETS.txt` after storing the password/token somewhere safe.
- The app stores the Telegram `file_id` and technical metadata, not the media itself, but it
  does temporarily store uploads/downloads under `/home/tgapp/.tgapp/` or Docker's `data/`.

## Troubleshooting

**The panel shows the parent site's PHP page for `/login` or `/tg/login`.**
The nginx install has no front-controller rewrite for the path-based routes. Apply
[`deploy/nginx-root.conf`](deploy/nginx-root.conf) for a root install or
[`deploy/nginx-tg.conf`](deploy/nginx-tg.conf) for a `/tg` subpath, and make sure `APP_URL`
matches that public path.

**Browser upload returns 413.**
Files up to `MAX_FILE_BYTES` (default `2147483648`, the 2 GiB MTProto bot ceiling) are
accepted; larger videos are split into parts, while other oversized files are rejected with
a visible error in the panel. A 413 during the chunked upload itself means `WEB_CHUNK_SIZE`
is larger than the web server's body limit:
the Docker nginx uses `client_max_body_size 2g`, which covers the app's 16 MiB maximum
chunk size, and any reverse proxy in front must allow at least the same size. If your
nginx host still uses its default `client_max_body_size 1m`, keep `WEB_CHUNK_SIZE=1048576`
(or lower) or raise the host limit.

**The daemon is offline in the panel.**
Host: start `tgapp`, or run `php bin/daemon.php`. Check `journalctl -u tgapp` and
`/home/tgapp/.tgapp/logs/daemon.log`.
Docker: `docker compose logs -f worker` and `make web-logs`. The worker waits for credentials
until `API_ID`, `API_HASH`, and `BOT_TOKEN` are present — in `data/.env` or as container
environment variables (which are synced into `data/.env` at startup); then restart with
`docker compose restart worker` if needed.

**Docker: permission denied connecting to the Docker daemon.**
Add your user to the `docker` group and log in again, or run Compose with `sudo`:
`sudo usermod -aG docker "$USER"`. Re-login is required for the group change to take effect.

**Docker: data files are root-owned or `data/.env` is not editable.**
The entrypoint runs as the owner of `./data`. Fix ownership once with
`sudo chown -R "$(id -u):$(id -g)" data`, then restart. Alternatively set `PUID` and `PGID`.

**Docker: port 8080 is already in use.**
Set `TGAPP_PORT=8081` (or another free port) in the Compose environment and run
`docker compose up -d`.

**Docker: the public panel still shows the old host app.**
Make sure the host nginx proxies the container (`/` for a root install, or `/tg/` for a subpath)
and preserves the path, then set `APP_URL` to the same public URL in `data/.env` and restart.

**A job fails with "Cannot resolve target".**
Add the bot to the channel/group as an administrator with post permission, then set the
target again with `/target`. Numeric IDs are the most reliable. Private channels have no
public name, so use `-100...` in `TARGET_CHANNELS` and `/target`; the panel still shows the
resolved title.

**The web channel picker is empty.**
Run `php bin/targets.php` (host) or `docker compose exec worker php bin/targets.php` to refresh
it, and make sure `TARGET_CHANNELS` contains valid IDs or `@usernames` for channels where the
bot is a member/admin. `/channels` in the bot triggers the same refresh.

**yt-dlp site fails.**
Check that `yt-dlp` is installed and current, and keep `ALLOW_YTDLP=true`. For age/region/login
restricted sites (including YouTube "sign in to confirm you're not a bot" errors), provide a
Netscape `cookies.txt`: owners can upload one in the Setup wizard's **yt-dlp cookies** section
(it is stored privately in the runtime dir, referenced by `YTDLP_COOKIES`, and can be removed
there again), or set `YTDLP_COOKIES` to a cookie file path manually. Export the file from a
browser signed in to the site (e.g. with a "Get cookies.txt LOCALLY" extension) and treat it
like a password — it contains your session. Restart the worker after changing it; update
`yt-dlp` when a site changes its extractor.

**Upload limit / large videos.**
MTProto bot accounts are limited to 2 GB per file, so keep `MAX_FILE_BYTES` at or below
`2147483648`. With `SPLIT_LARGE=true` (the default), a video larger than that is cut into
parts that each fit the limit and posted in order as separate messages with
`movie.part1of4.mp4` names and `Part 1/4` captions. The cut is a stream copy, so it is fast
and does not lose quality, but boundaries land on keyframes and sizes are approximate. All
but the last two parts are filled completely and the remainder is split evenly, so a 7 GB
video becomes roughly 2 + 2 + 1.5 + 1.5 GB rather than 2 + 2 + 2 + 1 GB. Set
`SPLIT_LARGE=false` to reject oversized files instead. Splitting needs free disk space for
the parts alongside the source (roughly twice the file size, more if a remux is also needed).

**Session is locked.**
Only one process may use a MadelineProto session. Stop the host `tgapp` service (or the Docker
worker with `docker compose stop worker`) before running `bin/login.php` or a second daemon.

## Project layout

```text
index.php                 Web front controller
assets/                   Dashboard CSS and JavaScript
bot/Bot.php               Telegram event handler and queue cron
bot/UploadService.php     Download/probe/remux/upload pipeline
src/Config.php            .env and runtime path loading
src/Database.php          SQLite schema
src/Queue.php             Job/upload/target queue
src/TargetRegistry.php    Resolves channel titles for the web picker
src/SourceResolver.php    URL, yt-dlp, local, and web sources
src/MediaProbe.php        ffprobe/ffmpeg integration
src/Util.php              HTTP download, process, and URL helpers
src/Web/App.php           Web panel, session auth, web API, v1 API
bin/                      setup, checks, daemon, login, CLI enqueue
deploy/                   systemd unit and optional nginx snippet
docs/                     API reference
Dockerfile                Multi-stage PHP 8.3 app image
docker-compose.yml        Web + worker services sharing ./data
docker/                   nginx, PHP, supervisor, and entrypoint config
Makefile                  Common Docker commands
data/                     Docker runtime data (ignored; .gitkeep only)
```

## License

MIT. See [LICENSE](LICENSE).
