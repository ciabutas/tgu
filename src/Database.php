<?php declare(strict_types=1);

namespace TgApp;

use PDO;

final class Database
{
    private PDO $pdo;

    public function __construct(private readonly string $path)
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create database directory: {$dir}");
        }
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA synchronous = NORMAL');
        $this->pdo->exec('PRAGMA busy_timeout = 10000');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        @chmod($path, 0600);
        $this->migrate();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function migrate(): void
    {
        $version = (int) $this->pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version >= 9) {
            return;
        }

        if ($version < 1) {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS jobs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    status TEXT NOT NULL DEFAULT 'queued',
    source_type TEXT NOT NULL,
    source_ref TEXT NOT NULL,
    source_meta TEXT NOT NULL DEFAULT '{}',
    target_peer TEXT NOT NULL DEFAULT '',
    resolved_peer TEXT NOT NULL DEFAULT '',
    caption TEXT NOT NULL DEFAULT '',
    parse_mode TEXT NOT NULL DEFAULT 'text',
    kind TEXT NOT NULL DEFAULT 'auto',
    requested_by TEXT NOT NULL DEFAULT '',
    notice_chat_id TEXT,
    notice_message_id INTEGER,
    file_path TEXT,
    file_name TEXT,
    file_size INTEGER,
    total_bytes INTEGER NOT NULL DEFAULT 0,
    mime TEXT,
    duration REAL,
    width INTEGER,
    height INTEGER,
    thumb_path TEXT,
    bytes_done INTEGER NOT NULL DEFAULT 0,
    progress REAL NOT NULL DEFAULT 0,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    available_at INTEGER NOT NULL DEFAULT 0,
    heartbeat_at INTEGER,
    error TEXT,
    message_id INTEGER,
    file_id TEXT,
    file_unique_id TEXT,
    idempotency_key TEXT,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    started_at INTEGER,
    finished_at INTEGER
);
CREATE INDEX IF NOT EXISTS idx_jobs_status_available ON jobs(status, available_at);
CREATE INDEX IF NOT EXISTS idx_jobs_created ON jobs(created_at);
CREATE UNIQUE INDEX IF NOT EXISTS idx_jobs_idempotency ON jobs(idempotency_key) WHERE idempotency_key IS NOT NULL;

CREATE TABLE IF NOT EXISTS chat_settings (
    chat_id TEXT PRIMARY KEY,
    default_target TEXT NOT NULL,
    updated_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS uploads (
    id TEXT PRIMARY KEY,
    name TEXT NOT NULL,
    size INTEGER NOT NULL,
    mime TEXT NOT NULL DEFAULT '',
    target TEXT NOT NULL DEFAULT '',
    caption TEXT NOT NULL DEFAULT '',
    kind TEXT NOT NULL DEFAULT 'auto',
    parse_mode TEXT NOT NULL DEFAULT 'text',
    chunk_size INTEGER NOT NULL,
    requested_by TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_uploads_created ON uploads(created_at);

CREATE TABLE IF NOT EXISTS login_attempts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ip TEXT NOT NULL,
    ts INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_ts ON login_attempts(ip, ts);

CREATE TABLE IF NOT EXISTS meta (
    key TEXT PRIMARY KEY,
    value TEXT NOT NULL
);
SQL);
        }

        if ($version < 2) {
            $hasNote = false;
            foreach ($this->pdo->query('PRAGMA table_info(jobs)')->fetchAll() as $column) {
                if (($column['name'] ?? '') === 'note') {
                    $hasNote = true;
                    break;
                }
            }
            if (!$hasNote) {
                $this->pdo->exec('ALTER TABLE jobs ADD COLUMN note TEXT');
            }
        }

        if ($version < 3) {
            $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS targets (
    peer_id TEXT PRIMARY KEY,
    title TEXT NOT NULL,
    username TEXT,
    updated_at INTEGER NOT NULL
);
SQL);
        }

        if ($version < 4) {
            $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    telegram_id INTEGER NOT NULL UNIQUE,
    phone TEXT NOT NULL DEFAULT '',
    first_name TEXT NOT NULL DEFAULT '',
    last_name TEXT NOT NULL DEFAULT '',
    username TEXT,
    status TEXT NOT NULL DEFAULT 'pending',
    is_admin INTEGER NOT NULL DEFAULT 0,
    session_path TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    last_login_at INTEGER
);
CREATE INDEX IF NOT EXISTS idx_users_status ON users(status);

CREATE TABLE IF NOT EXISTS user_channels (
    user_id INTEGER NOT NULL,
    peer_id TEXT NOT NULL,
    title TEXT NOT NULL,
    username TEXT,
    status TEXT NOT NULL DEFAULT 'needs_bot',
    checked_at INTEGER,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (user_id, peer_id)
);
CREATE INDEX IF NOT EXISTS idx_user_channels_user ON user_channels(user_id, status);
SQL);

            foreach (['jobs', 'uploads'] as $table) {
                $hasUser = false;
                foreach ($this->pdo->query("PRAGMA table_info({$table})")->fetchAll() as $column) {
                    if (($column['name'] ?? '') === 'user_id') {
                        $hasUser = true;
                        break;
                    }
                }
                if (!$hasUser) {
                    $this->pdo->exec("ALTER TABLE {$table} ADD COLUMN user_id INTEGER NOT NULL DEFAULT 0");
                }
            }
            $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_jobs_user_created ON jobs(user_id, created_at)');
        }

        if ($version < 5) {
            // Optional Google sign-in identity (linking is per Telegram
            // user). google_sub is Google's stable subject identifier for
            // the account; the unique partial index keeps one Google
            // account linked to at most one user.
            $columns = [];
            foreach ($this->pdo->query('PRAGMA table_info(users)')->fetchAll() as $column) {
                $columns[] = (string) ($column['name'] ?? '');
            }
            if (!in_array('google_sub', $columns, true)) {
                $this->pdo->exec('ALTER TABLE users ADD COLUMN google_sub TEXT');
            }
            if (!in_array('google_email', $columns, true)) {
                $this->pdo->exec('ALTER TABLE users ADD COLUMN google_email TEXT');
            }
            $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_users_google_sub ON users(google_sub) WHERE google_sub IS NOT NULL');
        }

        if ($version < 6) {
            // On-demand downloads of already-uploaded files (dashboard
            // "download" button). The worker stages the file from
            // Telegram into DOWNLOAD_DIR and the web UI serves it once,
            // then the row and staged file are removed. Staged rows are
            // kept for DOWNLOAD_TTL_SECONDS (24h) in case the browser
            // never picks the file up.
            $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS download_requests (
    job_id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL DEFAULT 0,
    file_id TEXT NOT NULL,
    file_name TEXT NOT NULL DEFAULT '',
    mime TEXT,
    size INTEGER NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'queued',
    progress REAL NOT NULL DEFAULT 0,
    bytes_done INTEGER NOT NULL DEFAULT 0,
    attempts INTEGER NOT NULL DEFAULT 0,
    max_attempts INTEGER NOT NULL DEFAULT 3,
    available_at INTEGER NOT NULL DEFAULT 0,
    heartbeat_at INTEGER,
    error TEXT,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL,
    finished_at INTEGER
);
CREATE INDEX IF NOT EXISTS idx_downloads_status_available ON download_requests(status, available_at);
SQL);
        }

        if ($version < 7) {
            // Snapshots of a channel's recent media posts for the owner
            // Repost page. Only the worker can read channel history (it
            // holds the bot MTProto session), so the web UI requests a
            // browse here and the worker fills posts_json with the
            // media file_ids it found. Rows expire after 24 hours.
            $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS repost_browses (
    peer_id TEXT PRIMARY KEY,
    title TEXT NOT NULL DEFAULT '',
    username TEXT,
    status TEXT NOT NULL DEFAULT 'queued',
    posts_json TEXT NOT NULL DEFAULT '[]',
    error TEXT,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_repost_browses_status ON repost_browses(status, created_at);
SQL);
        }

        if ($version < 8) {
            // Paginated browsing ("Load more"): append-mode requests keep
            // the loaded posts and continue below next_before_id (the
            // lowest message id not yet scanned); has_more flips false
            // when the scan reaches the channel's first message.
            $columns = [];
            foreach ($this->pdo->query('PRAGMA table_info(repost_browses)')->fetchAll() as $column) {
                $columns[] = (string) ($column['name'] ?? '');
            }
            if (!in_array('mode', $columns, true)) {
                $this->pdo->exec("ALTER TABLE repost_browses ADD COLUMN mode TEXT NOT NULL DEFAULT 'replace'");
            }
            if (!in_array('next_before_id', $columns, true)) {
                $this->pdo->exec('ALTER TABLE repost_browses ADD COLUMN next_before_id INTEGER');
            }
            if (!in_array('has_more', $columns, true)) {
                $this->pdo->exec('ALTER TABLE repost_browses ADD COLUMN has_more INTEGER NOT NULL DEFAULT 1');
            }
        }

        if ($version < 9) {
            // Optional MetaMask sign-in identity (linked per Telegram user).
            // The address is stored lowercase; the unique partial index
            // keeps one wallet linked to at most one user.
            $columns = [];
            foreach ($this->pdo->query('PRAGMA table_info(users)')->fetchAll() as $column) {
                $columns[] = (string) ($column['name'] ?? '');
            }
            if (!in_array('metamask_address', $columns, true)) {
                $this->pdo->exec('ALTER TABLE users ADD COLUMN metamask_address TEXT');
            }
            $this->pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_users_metamask_address ON users(metamask_address) WHERE metamask_address IS NOT NULL');
        }

        $this->pdo->exec('PRAGMA user_version = 9');
    }
}
