<?php
/**
 * Database — READ-ONLY PDO wrapper over the XenForo MySQL database.
 *
 * SECURITY (live server):
 *  - Application-level guard: ONLY SELECT / SHOW / DESCRIBE / EXPLAIN are allowed.
 *    Any attempt at INSERT/UPDATE/DELETE/ALTER/DROP/... throws an exception BEFORE execution.
 *  - Additionally, we set the MySQL session to READ ONLY mode where supported.
 *  - This is defensive design: even if a mutation slipped through somewhere, the database is protected.
 */

declare(strict_types=1);

namespace XFFM;

use PDO;
use PDOStatement;

final class Database
{
    private PDO $pdo;
    private string $prefix;

    /** Allowed leading SQL statement tokens (read-only). */
    private const ALLOWED_STATEMENTS = ['SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN'];

    public function __construct(Config $config)
    {
        $db = $config->db();
        $this->prefix = $config->tablePrefix();

        $this->pdo = new PDO(
            $config->dsn(),
            (string) ($db['username'] ?? ''),
            (string) ($db['password'] ?? ''),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // Send prepared statements to the server (safer, less memory)
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]
        );

        // Try to set the session read-only (best effort; not all versions support it).
        try {
            $this->pdo->exec('SET SESSION TRANSACTION READ ONLY');
        } catch (\Throwable $e) {
            // Not critical — the application-level guard is the primary protection.
        }
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * Prefix a table name (e.g. "user" -> "xf_user").
     */
    public function table(string $name): string
    {
        return $this->prefix . $name;
    }

    /**
     * Execute a read-only query with parameters.
     *
     * @param array<string,mixed>|array<int,mixed> $params
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        $this->assertReadOnly($sql);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    /**
     * Prepare a read-only statement (passes through the guard) and return it to
     * the caller for typed binding (e.g. PARAM_INT for LIMIT). Does not execute it.
     */
    public function prepareRead(string $sql): PDOStatement
    {
        $this->assertReadOnly($sql);
        return $this->pdo->prepare($sql);
    }

    /**
     * Fetch all rows.
     *
     * @param array<string,mixed>|array<int,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    /**
     * Fetch a single row or null.
     *
     * @param array<string,mixed>|array<int,mixed> $params
     * @return array<string,mixed>|null
     */
    public function fetchRow(string $sql, array $params = []): ?array
    {
        $row = $this->query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /**
     * Fetch a single scalar value.
     *
     * @param array<string,mixed>|array<int,mixed> $params
     * @return mixed
     */
    public function fetchValue(string $sql, array $params = [])
    {
        return $this->query($sql, $params)->fetchColumn();
    }

    /**
     * Quickly count table rows (without loading them).
     */
    public function count(string $table, string $where = '', array $params = []): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $this->quoteIdent($this->table($table));
        if ($where !== '') {
            $sql .= ' WHERE ' . $where;
        }
        return (int) $this->fetchValue($sql, $params);
    }

    /**
     * Whether the table exists in the current database.
     */
    public function tableExists(string $table): bool
    {
        // SHOW TABLES LIKE doesn't support a placeholder with native prepared statements,
        // so we use information_schema (allows parameters, stays read-only).
        $val = $this->fetchValue(
            'SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1',
            [$this->table($table)]
        );
        return $val !== false && $val !== null;
    }

    /**
     * Return the table's column names.
     *
     * @return array<int,string>
     */
    public function columns(string $table): array
    {
        $full = $this->quoteIdent($this->table($table));
        $rows = $this->fetchAll('SHOW COLUMNS FROM ' . $full);
        return array_map(static fn(array $r): string => (string) $r['Field'], $rows);
    }

    /**
     * Safe reading of an identifier (table/column) — allows only
     * alphanumerics and underscore, then wraps it in backticks.
     */
    public function quoteIdent(string $ident): string
    {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $ident)) {
            throw new \InvalidArgumentException('Invalid identifier: ' . $ident);
        }
        return '`' . $ident . '`';
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * GUARD: allow only read-only statements. Throws an exception otherwise.
     */
    private function assertReadOnly(string $sql): void
    {
        // Strip leading comments and whitespace to get the actual first token.
        $clean = preg_replace('/^\s*(?:\/\*.*?\*\/|--[^\n]*\n|#[^\n]*\n|\s)+/s', '', $sql);
        $clean = ltrim((string) $clean);
        $firstToken = strtoupper((string) strtok($clean, " \t\r\n("));

        if (!in_array($firstToken, self::ALLOWED_STATEMENTS, true)) {
            throw new \RuntimeException(
                'READ-ONLY GUARD: blocked non-read statement ("' . $firstToken
                . '"). The exporter may execute only SELECT/SHOW/DESCRIBE/EXPLAIN.'
            );
        }

        // Extra paranoia: forbid multiple statements in one string (; mid-statement).
        // We allow a trailing ';'.
        $trimmed = rtrim($clean, "; \t\r\n");
        if (strpos($trimmed, ';') !== false) {
            throw new \RuntimeException(
                'READ-ONLY GUARD: multiple statements are not allowed.'
            );
        }
    }
}
