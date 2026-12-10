# HTTP API

The API is bearer-token authenticated. It is intended for scripts and automation; the web
panel uses the session-based `/api/...` routes internally.

## Base URL and authentication

The API root is `https://tg.example.com/tg/index.php?r=%2Fapi%2Fv1`; individual endpoints append
their path to the encoded `r` value, as shown below. The `r` parameter is required by the
current host nginx setup. Other query parameters (for example `limit`) can be sent normally
after it. Docker's bundled nginx also accepts pretty paths such as `/tg/api/v1/health`.

```bash
# Host install
TOKEN=$(awk '/^API token:/ {print $3}' /home/tgapp/.tgapp/SECRETS.txt)
BASE='https://tg.example.com/tg/index.php'

# Docker install (default port 8080)
# TOKEN=$(awk '/^API token:/ {print $3}' data/SECRETS.txt)
# BASE='http://SERVER-IP:8080/tg/index.php'
```

Send the token on every `/api/v1` request:

```http
Authorization: Bearer <API_TOKEN>
```

`X-API-Token: <API_TOKEN>` is accepted as an alternative. Missing/invalid credentials return
`401 {"error":"unauthorized"}`.

There is also a small unauthenticated endpoint at
`https://tg.example.com/tg/index.php?r=%2Fhealth` and a detailed authenticated one at
`/api/v1/health`. The pretty path `/tg/health` works in the Docker image, or on the host after
the optional nginx rewrite is enabled.

## Job object

Most endpoints return a job shaped like:

```json
{
  "id": 42,
  "status": "uploading",
  "source_type": "url",
  "target": "@my_channel",
  "caption": "My video",
  "kind": "video",
  "requested_by": "api",
  "file_name": "video.mp4",
  "file_size": 132000000,
  "total_bytes": 132000000,
  "bytes_done": 66000000,
  "mime": "video/mp4",
  "duration": 300,
  "width": 1920,
  "height": 1080,
  "progress": 50.0,
  "attempts": 1,
  "max_attempts": 3,
  "error": null,
  "note": null,
  "message_id": null,
  "file_id": null,
  "file_unique_id": null,
  "created_at": 1796448000,
  "updated_at": 1796448005,
  "started_at": 1796448002,
  "finished_at": null,
  "source": "https://example.com/video.mp4"
}
```

Status values: `queued`, `starting`, `downloading`, `probing`, `uploading`, `done`, `failed`,
`canceled`.

After a successful send, `file_id` and `file_unique_id` contain the Bot API identifiers. Keep
`file_id` if you want to re-send the same media without uploading it again.

`note` is informational: for example, it explains why a video fell back to a document, that the
file was remuxed/transcoded for Telegram playback, or that it was sent to several targets.
Requesting `kind: "video"` also allows a transcode when the automatic verdict would be a
document.

`target` is stored as a comma-separated string. Multiple targets may be supplied as a
comma-separated string or as a JSON array; the worker prepares the source once and sends it
to each target. The job is marked `done` only when every target succeeds. A partial failure
includes the delivered count in `error`.

## Health

### `GET /health`

Unauthenticated and minimal; useful for a load balancer.

```bash
curl -sS 'https://tg.example.com/tg/index.php?r=%2Fhealth'
```

### `GET /api/v1/health`

Authenticated. Checks the daemon heartbeat and available media tools.

```bash
curl -sS -H "Authorization: Bearer $TOKEN" \
  "$BASE?r=%2Fapi%2Fv1%2Fhealth"
```

## Targets

### `GET /api/v1/targets`

Returns the channel picker cache: titles resolved through the Bot API from
`TARGET_CHANNELS`, `DEFAULT_TARGET`, and previous job targets. Private channels are included
with their numeric `-100...` ID and a `null` username. The list is refreshed by the worker at
startup, by `/channels` in the bot, or manually with `php bin/targets.php`.

```bash
curl -sS -H "Authorization: Bearer $TOKEN" \
  "$BASE?r=%2Fapi%2Fv1%2Ftargets"
```

```json
{
  "targets": [
    {"peer_id": "-1001111111111", "title": "My channel", "username": null},
    {"peer_id": "-1002222222222", "title": "Second channel", "username": "@second"}
  ],
  "default_target": "-1001111111111"
}
```

## Queue URL / yt-dlp

### `POST /api/v1/jobs`

Body:

| Field | Type | Notes |
| --- | --- | --- |
| `url` | string | Required. http(s) URL (`source` is also accepted). |
| `type` | string | `auto` (default), `url`, or `ytdlp`. `youtube` is accepted as an alias for `ytdlp`. |
| `target` | string \| string[] | Target channel(s)/chat(s); falls back to `DEFAULT_TARGET`. |
| `caption` | string | Up to 1024 characters. |
| `kind` | string | `auto` (default), `video`, `audio`, `document`, or `gif`. `auto` sends audio-only files as audio. |
| `parse_mode` | string | `text` (default), `html`, or `markdown`. |
| `idempotency_key` | string | Optional; repeated requests return the original job. |

`auto` first tries a direct HTTP download. If the response is an HTML page (or the direct
request fails), it retries with `yt-dlp` when `ALLOW_YTDLP=true`. Use `url` to force a direct
file download or `ytdlp` to force yt-dlp.

The `Idempotency-Key` HTTP header is also accepted. Response: `202 Accepted`.

```bash
curl -sS -X POST \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  "$BASE?r=%2Fapi%2Fv1%2Fjobs" \
  -d '{
    "url": "https://vimeo.com/123456789",
    "type": "ytdlp",
    "target": "@my_channel",
    "caption": "Example",
    "kind": "auto",
    "parse_mode": "text"
  }'
```

Send the same source to two channels by passing an array:

```json
{
  "url": "https://example.com/video.mp4",
  "target": ["-1001111111111", "-1002222222222"],
  "caption": "Both channels"
}
```

```json
{
  "id": 42,
  "job": { "id": 42, "status": "queued" }
}
```

The `job` object is abbreviated here; see [Job object](#job-object).

### `GET /api/v1/jobs`

Query parameters: `limit` (1-200, default 50), `offset` (default 0), optional `status`.

```bash
curl -sS -H "Authorization: Bearer $TOKEN" \
  "$BASE?r=%2Fapi%2Fv1%2Fjobs&limit=20&status=failed"
```

Response:

```json
{
  "jobs": [],
  "stats": {
    "queued": 0, "starting": 0, "downloading": 0, "probing": 0,
    "uploading": 0, "done": 0, "failed": 0, "canceled": 0, "total": 0
  }
}
```

### `GET /api/v1/jobs/<id>`

```bash
curl -sS -H "Authorization: Bearer $TOKEN" \
  "$BASE?r=%2Fapi%2Fv1%2Fjobs%2F42"
```

### `GET /api/v1/jobs/<id>/wait`

Long-polls for up to about 55 seconds. Returns `200` with the job when it reaches `done`,
`failed`, or `canceled`; returns `202` with `"timeout": true` and `"retry_after": 2` if it is
still running.

```bash
curl -sS -H "Authorization: Bearer $TOKEN" \
  "$BASE?r=%2Fapi%2Fv1%2Fjobs%2F42%2Fwait&timeout=50"
```

### `POST /api/v1/jobs/<id>/cancel`

Returns `200 {"ok":true}` if the job was canceled, or `409 {"ok":false}` if it was already
terminal.

## Chunked file upload

This is the API equivalent of the browser upload form. All chunks are written outside the web
root and assembled only after the final chunk.

### 1. Initialize

`POST /api/v1/uploads`

| Field | Type | Notes |
| --- | --- | --- |
| `name` | string | File name shown in Telegram. |
| `size` | integer | Exact size in bytes, at most `MAX_FILE_BYTES`. |
| `mime` | string | Optional; inferred from the extension. |
| `target` | string \| string[] | Optional if `DEFAULT_TARGET` is set. |
| `caption` | string | Up to 1024 characters. |
| `kind` | string | `auto`, `video`, `audio`, `document`, or `gif`. `auto` sends audio-only files as audio. |
| `parse_mode` | string | `text`, `html`, or `markdown`. |

```bash
curl -sS -X POST \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/json' \
  "$BASE?r=%2Fapi%2Fv1%2Fuploads" \
  -d '{"name":"movie.mp4","size":2621440,"target":"@my_channel"}'
```

```json
{
  "upload_id": "59611db4baa9f634119240c821feb71b",
  "chunk_size": 1048576,
  "chunks": 3,
  "max_file_bytes": 2147483648
}
```

### 2. Upload chunks

Send them in any order, but each index must be 0-based and each chunk (except the last) must
be exactly `chunk_size` bytes. The body is raw bytes, not multipart.

```bash
UPLOAD_ID='59611db4baa9f634119240c821feb71b'
r=$(printf '/api/v1/uploads/%s/0' "$UPLOAD_ID")

curl -sS -X PUT \
  -H "Authorization: Bearer $TOKEN" \
  -H 'Content-Type: application/octet-stream' \
  --data-binary @chunk-0.bin \
  "$BASE?r=$(python3 -c 'import sys,urllib.parse; print(urllib.parse.quote(sys.argv[1], safe=""))' "$r")"
```

Response per chunk:

```json
{"ok":true,"index":0,"size":1048576}
```

Optional integrity check: send `X-Chunk-SHA256: <lowercase hex>` with the chunk. A mismatch
returns `422` and discards that chunk.

If a chunk fails or the upload is abandoned, delete it:

```bash
curl -sS -X DELETE -H "Authorization: Bearer $TOKEN" \
  "$BASE?r=%2Fapi%2Fv1%2Fuploads%2F$UPLOAD_ID"
```

### 3. Complete

```bash
curl -sS -X POST -H "Authorization: Bearer $TOKEN" \
  "$BASE?r=%2Fapi%2Fv1%2Fuploads%2F$UPLOAD_ID%2Fcomplete"
```

`201 Created`:

```json
{
  "id": 43,
  "job": { "id": 43, "status": "queued" }
}
```

The assembled file is queued like any other job. Use `GET /api/v1/jobs/43/wait` and read the
final `file_id`.

## Error handling

Errors are JSON with an HTTP status:

```json
{"error":"No target configured"}
```

| Status | Meaning |
| --- | --- |
| `401` | Missing/invalid bearer token, or web session required. |
| `404` | Job/upload not found, or unknown route. |
| `409` | Job is already terminal and cannot be canceled. |
| `413` | File exceeds `MAX_FILE_BYTES`. |
| `419` | Web CSRF failure (not used by bearer API). |
| `422` | Invalid input, missing chunk, size/checksum mismatch. |
| `429` | Queue is full. |
| `500` | Internal server error; details are in `web.log` when `DEBUG=true`. |

## Notes and limits

- The API accepts jobs up to `MAX_FILE_BYTES` (default 2 GB, the MTProto bot limit).
- Chunk uploads default to 1 MiB so they fit nginx's default `client_max_body_size 1m`. If you
  raise the nginx limit, you can raise `WEB_CHUNK_SIZE`.
- Polling is fine; `wait` caps each HTTP request at roughly 55 seconds to stay below common
  proxy timeouts.
- The API does not expose a retry endpoint in v1. Use the web panel, the bot `/retry`, or fix
  the job and enqueue it again.
- `file_id` values are Bot API file IDs tied to this bot. Treat them as opaque strings.
- Stored jobs are pruned after `JOB_RETENTION_DAYS` (default 30). Keep your own copy of any
  `file_id` you need long-term.
