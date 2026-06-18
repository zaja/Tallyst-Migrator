<?php
/**
 * Schema — XenForo schema mapper.
 *
 * Defines all tables and key columns the exporter uses, and validates them
 * against the actual database (via introspection). Goal: before any export, know
 * that the schema matches expectations (XF 2.x) and warn about missing/extra
 * (addon) columns.
 *
 * We keep all table names WITHOUT the prefix; Database::table() adds "xf_".
 */

declare(strict_types=1);

namespace XFFM;

final class Schema
{
    /**
     * Required tables and their key columns that the exporter reads.
     * If a table or any of these columns is missing, validation is a FAIL.
     *
     * @var array<string, array<int,string>>
     */
    private const REQUIRED = [
        'user' => [
            'user_id', 'username', 'email', 'user_group_id', 'secondary_group_ids',
            'is_admin', 'is_moderator', 'user_state', 'register_date', 'message_count',
        ],
        'user_authenticate' => ['user_id', 'data'],
        'user_group' => ['user_group_id', 'title'],
        'node' => ['node_id', 'title', 'node_type_id', 'parent_node_id', 'display_order'],
        'thread' => [
            'thread_id', 'node_id', 'title', 'user_id', 'post_date',
            'first_post_id', 'last_post_date', 'discussion_state', 'reply_count',
        ],
        'post' => [
            'post_id', 'thread_id', 'user_id', 'post_date', 'message',
            'message_state', 'position',
        ],
        'conversation_master' => [
            'conversation_id', 'title', 'user_id', 'start_date', 'first_message_id',
        ],
        'conversation_message' => [
            'message_id', 'conversation_id', 'message_date', 'user_id', 'message',
        ],
        'conversation_recipient' => [
            'conversation_id', 'user_id', 'recipient_state', 'last_read_date',
        ],
        'attachment' => [
            'attachment_id', 'data_id', 'content_type', 'content_id', 'attach_date',
        ],
        'attachment_data' => [
            'data_id', 'user_id', 'filename', 'file_size', 'file_hash',
            'width', 'height',
        ],
        'permission_entry_content' => [
            'content_type', 'content_id', 'user_group_id', 'permission_group_id',
            'permission_id', 'permission_value',
        ],
    ];

    /**
     * Optional tables (addon/feature dependent). Missing = WARNING, not FAIL.
     *
     * @var array<string, array<int,string>>
     */
    private const OPTIONAL = [
        // User signatures (UsersExporter JOINs them if the table exists).
        'user_profile' => ['user_id', 'signature'],
        'reaction' => ['reaction_id'],
        'reaction_content' => ['reaction_content_id', 'reaction_id', 'content_type', 'content_id', 'reaction_user_id'],
        'permission_entry' => ['user_group_id', 'permission_group_id', 'permission_id', 'permission_value'],
        'thread_prefix' => ['prefix_id'],
        'tag' => ['tag_id', 'tag'],
        'tag_content' => ['tag_id', 'content_type', 'content_id'],
        // XF "Page" nodes (PagesExporter; content is in xf_template _page_node.N).
        'page' => ['node_id', 'publish_date', 'modified_date', 'callback_class'],
        'template' => ['template_id', 'type', 'title', 'style_id', 'template'],
    ];

    private Database $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /**
     * Run the full schema validation.
     *
     * @return array{
     *   ok: bool,
     *   required: array<int,array{table:string,exists:bool,missing_columns:array<int,string>,ok:bool,count:?int}>,
     *   optional: array<int,array{table:string,exists:bool,missing_columns:array<int,string>,count:?int}>,
     *   errors: array<int,string>,
     *   warnings: array<int,string>
     * }
     */
    public function validate(): array
    {
        $errors = [];
        $warnings = [];
        $requiredReport = [];
        $optionalReport = [];

        foreach (self::REQUIRED as $table => $cols) {
            $entry = $this->inspect($table, $cols);
            $entry['ok'] = $entry['exists'] && empty($entry['missing_columns']);
            if (!$entry['exists']) {
                $errors[] = "Missing required table: " . $this->db->table($table);
            } elseif (!empty($entry['missing_columns'])) {
                $errors[] = "Table " . $this->db->table($table)
                    . " is missing columns: " . implode(', ', $entry['missing_columns']);
            }
            $requiredReport[] = $entry;
        }

        foreach (self::OPTIONAL as $table => $cols) {
            $entry = $this->inspect($table, $cols);
            if (!$entry['exists']) {
                $warnings[] = "Optional table " . $this->db->table($table)
                    . " does not exist (the corresponding phase is skipped).";
            } elseif (!empty($entry['missing_columns'])) {
                $warnings[] = "Optional table " . $this->db->table($table)
                    . " is missing columns: " . implode(', ', $entry['missing_columns']);
            }
            unset($entry['ok']);
            $optionalReport[] = $entry;
        }

        return [
            'ok' => empty($errors),
            'required' => $requiredReport,
            'optional' => $optionalReport,
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * Introspect a single table: existence, missing columns, row count.
     *
     * @param array<int,string> $expectedCols
     * @return array{table:string,exists:bool,missing_columns:array<int,string>,count:?int}
     */
    private function inspect(string $table, array $expectedCols): array
    {
        if (!$this->db->tableExists($table)) {
            return [
                'table' => $this->db->table($table),
                'exists' => false,
                'missing_columns' => $expectedCols,
                'count' => null,
            ];
        }

        $actual = $this->db->columns($table);
        $missing = array_values(array_diff($expectedCols, $actual));

        // Row count — useful context in the dashboard (fast on InnoDB approx? no,
        // COUNT(*) is exact; tables are of moderate size except post/conversation).
        $count = null;
        try {
            $count = $this->db->count($table);
        } catch (\Throwable $e) {
            // ignore
        }

        return [
            'table' => $this->db->table($table),
            'exists' => true,
            'missing_columns' => $missing,
            'count' => $count,
        ];
    }

    /**
     * List of logical names of the required tables (without prefix).
     *
     * @return array<int,string>
     */
    public static function requiredTables(): array
    {
        return array_keys(self::REQUIRED);
    }
}
