<?php
/**
 * Config — loads XenForo DB credentials from ../src/config.php (READ-ONLY)
 * and holds the migrator settings.
 *
 * Never writes to the XenForo config. Only reads the $config['db'] block.
 */

declare(strict_types=1);

namespace XFFM;

final class Config
{
    /** @var array<string,mixed> */
    private array $db;

    /** @var array<string,mixed> */
    private array $settings;

    /**
     * @param array<string,mixed> $db
     * @param array<string,mixed> $settings
     */
    private function __construct(array $db, array $settings)
    {
        $this->db = $db;
        $this->settings = $settings;
    }

    /**
     * Load the XenForo config and extract only the DB block.
     */
    public static function load(): self
    {
        $path = XFFM_XF_CONFIG;
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException(
                'Cannot read XenForo config: ' . $path
            );
        }

        // XenForo config.php defines $config['db'][...]. We load it in an isolated
        // scope so we don't pollute the global namespace.
        $config = self::loadXfConfigFile($path);

        if (empty($config['db']) || !is_array($config['db'])) {
            throw new \RuntimeException('XenForo config has no $config[\'db\'] block.');
        }

        $db = $config['db'];
        // Defaults
        $db['host'] = $db['host'] ?? '127.0.0.1';
        $db['port'] = (string) ($db['port'] ?? '3306');
        $db['charset'] = $db['charset'] ?? 'utf8mb4';

        // Table prefix (XenForo uses xf_ by default)
        $prefix = $config['db']['tablePrefix'] ?? 'xf_';

        $fullUnicode = !empty($config['fullUnicode']);

        $settings = [
            'table_prefix' => $prefix,
            'full_unicode' => $fullUnicode,
            // Chunk size per heartbeat iteration
            'chunk_size' => 1000,
            // Maximum run time per HTTP request before we return "continue"
            'time_budget_seconds' => 20,
            // Memory safety margin (percentage of memory_limit) for early abort
            'memory_budget_pct' => 80,
        ];

        return new self($db, $settings);
    }

    /**
     * Isolated loading of the XF config file.
     *
     * @return array<string,mixed>
     */
    private static function loadXfConfigFile(string $path): array
    {
        $config = [];
        // config.php internally does $config['...'] = ...; so we just include it.
        require $path;
        /** @var array<string,mixed> $config */
        return $config;
    }

    /** @return array<string,mixed> */
    public function db(): array
    {
        return $this->db;
    }

    public function tablePrefix(): string
    {
        return (string) $this->settings['table_prefix'];
    }

    public function isFullUnicode(): bool
    {
        return (bool) $this->settings['full_unicode'];
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        return $this->settings[$key] ?? $default;
    }

    public function set(string $key, $value): void
    {
        $this->settings[$key] = $value;
    }

    /**
     * DSN string for the PDO MySQL connection.
     */
    public function dsn(): string
    {
        return sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=%s',
            $this->db['host'],
            $this->db['port'],
            $this->db['dbname'],
            $this->db['charset']
        );
    }
}
