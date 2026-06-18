<?php
/**
 * State — SQLite import state (resume, ID maps, audit, settings).
 *
 * Tables:
 *  - settings(key, value)                       arbitrary import settings
 *  - tasks(name, status, processed, total, cursor, updated_at)   phase progress
 *  - idmap(type, xf_id, flarum_id)              XF -> Flarum ID mapping
 *  - audit(channel, tag, reason, count)         aggregated lossy/skip decisions
 *
 * idmap is the heart of ID preservation/reconciliation: e.g. type='user' xf_id=1
 * flarum_id=1 (admin), or type='group' xf_id=5 flarum_id=7 (newly created).
 */

declare(strict_types=1);

namespace XFIM;

final class State
{
    private \PDO $pdo;

    public function __construct(?string $path = null)
    {
        $path = $path ?? (XFIM_STATE_DIR . '/import.sqlite');
        $this->pdo = new \PDO('sqlite:' . $path);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA synchronous = NORMAL');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT
        )');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS tasks (
            name TEXT PRIMARY KEY,
            status TEXT NOT NULL DEFAULT "pending",
            processed INTEGER NOT NULL DEFAULT 0,
            total INTEGER NOT NULL DEFAULT 0,
            cursor INTEGER NOT NULL DEFAULT 0,
            updated_at INTEGER NOT NULL DEFAULT 0
        )');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS idmap (
            type TEXT NOT NULL,
            xf_id INTEGER NOT NULL,
            flarum_id INTEGER NOT NULL,
            PRIMARY KEY (type, xf_id)
        )');
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_idmap_flarum ON idmap (type, flarum_id)');
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS audit (
            channel TEXT NOT NULL,
            tag TEXT NOT NULL,
            reason TEXT,
            count INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (channel, tag)
        )');
        // Mapping of XF attachment -> fof/upload file (for embedding in post content).
        $this->pdo->exec('CREATE TABLE IF NOT EXISTS attachmap (
            attach_id INTEGER PRIMARY KEY,
            uuid TEXT NOT NULL,
            url TEXT NOT NULL,
            is_image INTEGER NOT NULL DEFAULT 0,
            name TEXT
        )');
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    // --- Settings ---------------------------------------------------------

    public function getSetting(string $key, ?string $default = null): ?string
    {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $v = $stmt->fetchColumn();
        return $v === false ? $default : (string) $v;
    }

    public function setSetting(string $key, string $value): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value');
        $stmt->execute([$key, $value]);
    }

    // --- Tasks ------------------------------------------------------------

    /** @return array{name:string,status:string,processed:int,total:int,cursor:int}|null */
    public function getTask(string $name): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM tasks WHERE name = ?');
        $stmt->execute([$name]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public function ensureTask(string $name, int $total): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO tasks (name, status, total, updated_at)
            VALUES (?, "pending", ?, ?)
            ON CONFLICT(name) DO UPDATE SET total = excluded.total, updated_at = excluded.updated_at');
        $stmt->execute([$name, $total, time()]);
    }

    public function updateTask(string $name, string $status, int $processed, int $cursor): void
    {
        $stmt = $this->pdo->prepare('UPDATE tasks SET status = ?, processed = ?, cursor = ?, updated_at = ? WHERE name = ?');
        $stmt->execute([$status, $processed, $cursor, time(), $name]);
    }

    /** @return array<int,array<string,mixed>> */
    public function allTasks(): array
    {
        return $this->pdo->query('SELECT * FROM tasks ORDER BY name')->fetchAll();
    }

    // --- ID map -----------------------------------------------------------

    public function mapId(string $type, int $xfId, int $flarumId): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO idmap (type, xf_id, flarum_id) VALUES (?, ?, ?)
            ON CONFLICT(type, xf_id) DO UPDATE SET flarum_id = excluded.flarum_id');
        $stmt->execute([$type, $xfId, $flarumId]);
    }

    /** Batch write of mappings within a single transaction. @param array<int,int> $pairs xf_id => flarum_id */
    public function mapIdBatch(string $type, array $pairs): void
    {
        if ($pairs === []) {
            return;
        }
        $stmt = $this->pdo->prepare('INSERT INTO idmap (type, xf_id, flarum_id) VALUES (?, ?, ?)
            ON CONFLICT(type, xf_id) DO UPDATE SET flarum_id = excluded.flarum_id');
        foreach ($pairs as $xfId => $flarumId) {
            $stmt->execute([$type, (int) $xfId, (int) $flarumId]);
        }
    }

    public function getMappedId(string $type, int $xfId): ?int
    {
        $stmt = $this->pdo->prepare('SELECT flarum_id FROM idmap WHERE type = ? AND xf_id = ?');
        $stmt->execute([$type, $xfId]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (int) $v;
    }

    /** @return array<int,int> xf_id => flarum_id */
    public function getMap(string $type): array
    {
        $stmt = $this->pdo->prepare('SELECT xf_id, flarum_id FROM idmap WHERE type = ?');
        $stmt->execute([$type]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[(int) $r['xf_id']] = (int) $r['flarum_id'];
        }
        return $out;
    }

    public function countMapped(string $type): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM idmap WHERE type = ?');
        $stmt->execute([$type]);
        return (int) $stmt->fetchColumn();
    }

    // --- Attachment map ---------------------------------------------------

    /**
     * Batch write of attachment mappings.
     * @param array<int,array{attach_id:int,uuid:string,url:string,is_image:int,name:string}> $rows
     */
    public function mapAttachBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $stmt = $this->pdo->prepare('INSERT INTO attachmap (attach_id, uuid, url, is_image, name)
            VALUES (?, ?, ?, ?, ?)
            ON CONFLICT(attach_id) DO UPDATE SET uuid = excluded.uuid, url = excluded.url,
                is_image = excluded.is_image, name = excluded.name');
        foreach ($rows as $r) {
            $stmt->execute([(int) $r['attach_id'], $r['uuid'], $r['url'], (int) $r['is_image'], $r['name']]);
        }
    }

    /** @return array<int,array{uuid:string,url:string,is_image:int,name:string}> attach_id => data */
    public function getAttachMap(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT attach_id, uuid, url, is_image, name FROM attachmap')->fetchAll() as $r) {
            $out[(int) $r['attach_id']] = [
                'uuid' => (string) $r['uuid'],
                'url' => (string) $r['url'],
                'is_image' => (int) $r['is_image'],
                'name' => (string) $r['name'],
            ];
        }
        return $out;
    }

    public function countAttachMap(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM attachmap')->fetchColumn();
    }

    // --- Audit ------------------------------------------------------------

    public function addAudit(string $channel, string $tag, string $reason, int $count = 1): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO audit (channel, tag, reason, count) VALUES (?, ?, ?, ?)
            ON CONFLICT(channel, tag) DO UPDATE SET count = count + excluded.count, reason = excluded.reason');
        $stmt->execute([$channel, $tag, $reason, $count]);
    }

    /** @return array<int,array{tag:string,reason:string,count:int}> */
    public function getAudit(string $channel): array
    {
        $stmt = $this->pdo->prepare('SELECT tag, reason, count FROM audit WHERE channel = ? ORDER BY count DESC');
        $stmt->execute([$channel]);
        return $stmt->fetchAll();
    }

    public function transaction(callable $fn): void
    {
        $this->pdo->beginTransaction();
        try {
            $fn();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
