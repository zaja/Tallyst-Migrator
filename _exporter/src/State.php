<?php
/**
 * State — SQLite state database for the migrator.
 *
 * Solves the problem of the JSON state file getting corrupted under frequent
 * reads/writes during a long export (1M+ rows). SQLite has atomic locking
 * and is built into PHP 7.4+ (pdo_sqlite).
 *
 * Tables:
 *  - settings(key, value)          : global settings of the current run
 *  - tasks(name, status, cursor,   : progress per export phase (resume)
 *          processed, total, updated_at)
 *  - logs(id, ts, level, channel,  : audit / diagnostics
 *         message)
 */

declare(strict_types=1);

namespace XFFM;

use PDO;

final class State
{
    private PDO $db;
    private string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? (XFFM_STATE_DIR . '/state.sqlite');
        $this->db = new PDO('sqlite:' . $this->path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // WAL = better concurrency and resilience to interruptions.
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA synchronous = NORMAL');
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS tasks (
            name TEXT PRIMARY KEY,
            status TEXT NOT NULL DEFAULT "pending",
            cursor INTEGER NOT NULL DEFAULT 0,
            processed INTEGER NOT NULL DEFAULT 0,
            total INTEGER NOT NULL DEFAULT 0,
            updated_at INTEGER NOT NULL DEFAULT 0
        )');
        $this->db->exec('CREATE TABLE IF NOT EXISTS logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ts INTEGER NOT NULL,
            level TEXT NOT NULL,
            channel TEXT NOT NULL,
            message TEXT NOT NULL
        )');
        // Aggregated audit of transformations (across heartbeat requests).
        $this->db->exec('CREATE TABLE IF NOT EXISTS audit (
            channel TEXT NOT NULL,
            tag TEXT NOT NULL,
            reason TEXT NOT NULL DEFAULT "",
            count INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (channel, tag)
        )');
    }

    // --- Audit (aggregated transformation counters) ------------------------

    /**
     * Increment the audit counter for (channel, tag).
     */
    public function addAudit(string $channel, string $tag, string $reason, int $delta = 1): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO audit (channel, tag, reason, count) VALUES (?, ?, ?, ?)
             ON CONFLICT(channel, tag) DO UPDATE SET count = count + excluded.count, reason = excluded.reason'
        );
        $stmt->execute([$channel, $tag, $reason, $delta]);
    }

    /**
     * Fetch audit records for a channel.
     *
     * @return array<int,array{tag:string,reason:string,count:int}>
     */
    public function getAudit(string $channel): array
    {
        $stmt = $this->db->prepare('SELECT tag, reason, count FROM audit WHERE channel = ? ORDER BY count DESC');
        $stmt->execute([$channel]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[] = ['tag' => (string) $r['tag'], 'reason' => (string) $r['reason'], 'count' => (int) $r['count']];
        }
        return $out;
    }

    public function clearAudit(string $channel): void
    {
        $stmt = $this->db->prepare('DELETE FROM audit WHERE channel = ?');
        $stmt->execute([$channel]);
    }

    // --- Settings -----------------------------------------------------------

    public function getSetting(string $key, ?string $default = null): ?string
    {
        $stmt = $this->db->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        return $val === false ? $default : (string) $val;
    }

    public function setSetting(string $key, string $value): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO settings (key, value) VALUES (?, ?)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value'
        );
        $stmt->execute([$key, $value]);
    }

    // --- Tasks (resume cursors) --------------------------------------------

    /**
     * Return the task state (creates it if it doesn't exist).
     *
     * @return array{name:string,status:string,cursor:int,processed:int,total:int,updated_at:int}
     */
    public function task(string $name): array
    {
        $stmt = $this->db->prepare('SELECT * FROM tasks WHERE name = ?');
        $stmt->execute([$name]);
        $row = $stmt->fetch();
        if ($row === false) {
            $this->db->prepare(
                'INSERT INTO tasks (name, status, updated_at) VALUES (?, "pending", ?)'
            )->execute([$name, time()]);
            return [
                'name' => $name, 'status' => 'pending', 'cursor' => 0,
                'processed' => 0, 'total' => 0, 'updated_at' => time(),
            ];
        }
        return [
            'name' => (string) $row['name'],
            'status' => (string) $row['status'],
            'cursor' => (int) $row['cursor'],
            'processed' => (int) $row['processed'],
            'total' => (int) $row['total'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    public function updateTask(
        string $name,
        ?string $status = null,
        ?int $cursor = null,
        ?int $processed = null,
        ?int $total = null
    ): void {
        $current = $this->task($name);
        $stmt = $this->db->prepare(
            'UPDATE tasks SET status = ?, cursor = ?, processed = ?, total = ?, updated_at = ?
             WHERE name = ?'
        );
        $stmt->execute([
            $status ?? $current['status'],
            $cursor ?? $current['cursor'],
            $processed ?? $current['processed'],
            $total ?? $current['total'],
            time(),
            $name,
        ]);
    }

    /** @return array<int,array<string,mixed>> */
    public function allTasks(): array
    {
        return $this->db->query('SELECT * FROM tasks ORDER BY name')->fetchAll();
    }

    /**
     * Full state reset: clears ALL tables (tasks, settings, audit, logs).
     * The file remains (open connection); equivalent to a "fresh" database. The
     * access token is not here (state/.access_token), so it is not affected.
     */
    public function resetAll(): void
    {
        $this->db->exec('DELETE FROM tasks');
        $this->db->exec('DELETE FROM settings');
        $this->db->exec('DELETE FROM audit');
        $this->db->exec('DELETE FROM logs');
    }

    // --- Logs ---------------------------------------------------------------

    public function log(string $level, string $channel, string $message): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO logs (ts, level, channel, message) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([time(), $level, $channel, $message]);
    }

    /** @return array<int,array<string,mixed>> */
    public function recentLogs(int $limit = 100): array
    {
        $stmt = $this->db->prepare('SELECT * FROM logs ORDER BY id DESC LIMIT ?');
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function path(): string
    {
        return $this->path;
    }
}
