<?php
/**
 * UsersExporter — exports xf_user (+ xf_user_authenticate, xf_user_profile) into users.jsonl.
 *
 * Lossless: basic profile, primary + secondary groups, staff flags,
 * user state, avatar metadata (date/dimensions/highdpi/gravatar),
 * signature (BBCode -> Markdown as with posts) and password hash (PasswordExtractor).
 * All lossy decisions (banned -> suspended, email_confirm -> ?) are left for import.
 *
 * Note: avatar FILES (on disk) are exported by AvatarsExporter (manifest strategy);
 * here we only have the metadata from xf_user.
 */

declare(strict_types=1);

namespace XFFM\Export;

use XFFM\Bbcode\Markdown;
use XFFM\Database;
use XFFM\State;

final class UsersExporter extends AbstractExporter
{
    private PasswordExtractor $passwords;
    private State $state;
    private Markdown $md;

    /** Whether the database has xf_user_profile (signatures live there); otherwise we skip the JOIN. */
    private bool $hasProfile;

    /** Whether the database has xf_user_ban (ban end dates). */
    private bool $hasBans;

    /** Buffer of audit counters for signature conversion (flushed in afterBatch()). */
    private array $auditBuffer = [];

    /** Audit channel = taskName ('users') so that Engine::reset() clears it. */
    private const AUDIT_CHANNEL = 'users';

    public function __construct(Database $db, State $state)
    {
        parent::__construct($db);
        $this->passwords = new PasswordExtractor();
        $this->state = $state;
        $this->md = new Markdown();
        $this->hasProfile = $db->tableExists('user_profile');
        $this->hasBans = $db->tableExists('user_ban');
    }

    public function taskName(): string
    {
        return 'users';
    }

    public function outputFilename(): string
    {
        return 'users.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('user');
    }

    protected function baseSelect(): string
    {
        $u = $this->db->quoteIdent($this->db->table('user'));
        $a = $this->db->quoteIdent($this->db->table('user_authenticate'));
        $sql = 'SELECT u.*, a.scheme_class AS _scheme, a.data AS _authdata';
        if ($this->hasProfile) {
            $sql .= ', p.signature AS _signature';
        }
        if ($this->hasBans) {
            $sql .= ', b.end_date AS _ban_end';
        }
        $sql .= ' FROM ' . $u . ' u'
            . ' LEFT JOIN ' . $a . ' a ON a.user_id = u.user_id';
        if ($this->hasProfile) {
            $p = $this->db->quoteIdent($this->db->table('user_profile'));
            $sql .= ' LEFT JOIN ' . $p . ' p ON p.user_id = u.user_id';
        }
        if ($this->hasBans) {
            $b = $this->db->quoteIdent($this->db->table('user_ban'));
            $sql .= ' LEFT JOIN ' . $b . ' b ON b.user_id = u.user_id';
        }
        return $sql;
    }

    protected function keyExpression(): string
    {
        return 'u.user_id';
    }

    protected function keyColumn(): string
    {
        return 'user_id';
    }

    public function transform(array $row): ?array
    {
        $secondary = $this->parseGroupIds((string) ($row['secondary_group_ids'] ?? ''));

        $pw = $this->passwords->extract(
            isset($row['_scheme']) ? (string) $row['_scheme'] : null,
            isset($row['_authdata']) ? (string) $row['_authdata'] : null
        );

        $gravatar = trim((string) ($row['gravatar'] ?? ''));

        return [
            'user_id' => (int) $row['user_id'],
            'username' => (string) ($row['username'] ?? ''),
            'email' => (string) ($row['email'] ?? ''),
            'user_group_id' => (int) ($row['user_group_id'] ?? 0),
            'secondary_group_ids' => $secondary,
            'is_admin' => (int) ($row['is_admin'] ?? 0) === 1,
            'is_moderator' => (int) ($row['is_moderator'] ?? 0) === 1,
            'user_state' => (string) ($row['user_state'] ?? ''),
            'is_banned' => (int) ($row['is_banned'] ?? 0) === 1,
            'ban_end_date' => (int) ($row['_ban_end'] ?? 0), // 0 = permanent
            'register_date' => (int) ($row['register_date'] ?? 0),
            'last_activity' => (int) ($row['last_activity'] ?? 0),
            'message_count' => (int) ($row['message_count'] ?? 0),
            // Avatar metadata; physical files -> AvatarsExporter (avatars.jsonl).
            'avatar_date' => (int) ($row['avatar_date'] ?? 0),
            'avatar_width' => (int) ($row['avatar_width'] ?? 0),
            'avatar_height' => (int) ($row['avatar_height'] ?? 0),
            'avatar_highdpi' => (int) ($row['avatar_highdpi'] ?? 0) === 1,
            'gravatar' => $gravatar !== '' ? $gravatar : null,
            'custom_title' => $row['custom_title'] ?? null,
            'timezone' => $row['timezone'] ?? null,
            'signature' => $this->convertSignature($row),
            'password' => $pw,
        ];
    }

    /**
     * Signature from xf_user_profile (BBCode) -> Markdown, same pipeline as posts.
     * Lossy conversions (color/size/spoiler...) are aggregated into the 'users' audit channel.
     * Returns null if there is no signature (or the profile table does not exist).
     */
    private function convertSignature(array $row): ?string
    {
        $raw = trim((string) ($row['_signature'] ?? ''));
        if ($raw === '') {
            return null;
        }
        $res = $this->md->convert($raw);
        foreach ($res['audit'] as $a) {
            $tag = $a['tag'];
            if (!isset($this->auditBuffer[$tag])) {
                $this->auditBuffer[$tag] = ['reason' => $a['reason'], 'count' => 0];
            }
            $this->auditBuffer[$tag]['count']++;
        }
        return $res['markdown'];
    }

    public function afterBatch(): void
    {
        if ($this->auditBuffer === []) {
            return;
        }
        foreach ($this->auditBuffer as $tag => $info) {
            $this->state->addAudit(self::AUDIT_CHANNEL, (string) $tag, (string) $info['reason'], (int) $info['count']);
        }
        $this->auditBuffer = [];
    }

    public function finalize(): void
    {
        // Flush any remaining audit buffer (defensive; afterBatch already empties it).
        $this->afterBatch();
    }

    /**
     * "3,4" -> [3,4]; empty -> [].
     *
     * @return array<int,int>
     */
    private function parseGroupIds(string $csv): array
    {
        if ($csv === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $csv) as $part) {
            $part = trim($part);
            if ($part !== '' && ctype_digit($part)) {
                $out[] = (int) $part;
            }
        }
        return $out;
    }
}
