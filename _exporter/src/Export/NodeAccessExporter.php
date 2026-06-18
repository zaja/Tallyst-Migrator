<?php
/**
 * NodeAccessExporter — exports the effective forum visibility into node_access.jsonl.
 *
 * Private forums in XenForo are created via an override: the global viewNode is "allow"
 * for everyone, and privacy is achieved by setting a broad group (e.g. Members)
 * to "reset" (losing the inherited allow), and staff to "content_allow".
 *
 * This exporter:
 *  - computes the EFFECTIVE visibility per group (best effort, source="computed"),
 *  - the is_restricted flag = the general membership (group 2) does NOT see the forum,
 *  - also keeps the RAW group and user-level records (lossless) because some nodes
 *    (e.g. 272) regulate access per individual user.
 *
 * Resolution (root->node along the path):
 *   global allow/unset/deny  ->  at each node: deny=>end(false),
 *   content_allow=>allow, reset=>unset.  Visible iff the final state = allow.
 *   "deny" (Never) is final and cannot be overridden by an allow further down.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class NodeAccessExporter extends AbstractExporter
{
    private bool $loaded = false;

    /** @var array<int,int> node_id => parent_node_id */
    private array $parent = [];

    /** @var array<int,string> group_id => allow|deny|unset (global viewNode) */
    private array $globalView = [];

    /** @var array<int,array<int,string>> node_id => [group_id => viewNode value] */
    private array $groupNode = [];

    /** @var array<int,array<int,string>> node_id => [user_id => viewNode value] */
    private array $userNode = [];

    /** @var array<int,int> list of all real group_id values */
    private array $groupIds = [];

    public function taskName(): string
    {
        return 'node_access';
    }

    public function outputFilename(): string
    {
        return 'node_access.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('node');
    }

    protected function baseSelect(): string
    {
        return 'SELECT * FROM ' . $this->db->quoteIdent($this->db->table('node'));
    }

    protected function keyExpression(): string
    {
        return 'node_id';
    }

    protected function keyColumn(): string
    {
        return 'node_id';
    }

    public function transform(array $row): ?array
    {
        $this->ensureLoaded();
        $nodeId = (int) $row['node_id'];

        $allowed = [];
        $denied = [];
        foreach ($this->groupIds as $gid) {
            if ($this->effectiveView($nodeId, $gid)) {
                $allowed[] = $gid;
            } else {
                $denied[] = $gid;
            }
        }

        // is_restricted: the general membership group (2) does not see the forum.
        $isRestricted = !in_array(2, $allowed, true);

        // User-level overrides (lossless): who is explicitly allow/deny.
        $userAllow = [];
        $userDeny = [];
        foreach ($this->userNode[$nodeId] ?? [] as $uid => $val) {
            if ($val === 'content_allow') {
                $userAllow[] = (int) $uid;
            } elseif ($val === 'deny') {
                $userDeny[] = (int) $uid;
            }
        }

        return [
            'node_id' => $nodeId,
            'title' => (string) ($row['title'] ?? ''),
            'node_type_id' => (string) ($row['node_type_id'] ?? ''),
            'is_restricted' => $isRestricted,
            'has_user_level_perms' => !empty($this->userNode[$nodeId]),
            // needs_review = any signal that the forum is not simply public
            // (group-restricted OR regulated per individual user).
            'needs_review' => $isRestricted || !empty($this->userNode[$nodeId]),
            'view_allowed_groups' => $allowed,
            'view_denied_groups' => $denied,
            'user_allow' => $userAllow,
            'user_deny' => $userDeny,
            'source' => 'computed',
        ];
    }

    /**
     * Effective visibility of a group on a node (viewNode), with inheritance.
     */
    private function effectiveView(int $nodeId, int $groupId): bool
    {
        $path = $this->pathToRoot($nodeId); // root .. node
        $state = $this->globalView[$groupId] ?? 'unset';

        foreach ($path as $n) {
            $val = $this->groupNode[$n][$groupId] ?? null;
            if ($val === 'deny') {
                return false; // Never is final
            }
            if ($val === 'content_allow') {
                $state = 'allow';
            } elseif ($val === 'reset') {
                $state = 'unset';
            }
            // use_int / null -> no change
        }

        return $state === 'allow';
    }

    /**
     * Path from the root to the node (inclusive), ordered root->node.
     *
     * @return array<int,int>
     */
    private function pathToRoot(int $nodeId): array
    {
        $chain = [];
        $cur = $nodeId;
        $guard = 0;
        while ($cur > 0 && isset($this->parent[$cur]) && $guard < 1000) {
            $chain[] = $cur;
            $cur = $this->parent[$cur];
            $guard++;
        }
        if ($cur > 0) {
            $chain[] = $cur; // root node without a registered parent
        }
        return array_reverse($chain);
    }

    private function ensureLoaded(): void
    {
        if ($this->loaded) {
            return;
        }

        // Tree
        foreach ($this->db->fetchAll('SELECT node_id, parent_node_id FROM ' . $this->db->quoteIdent($this->db->table('node'))) as $r) {
            $this->parent[(int) $r['node_id']] = (int) $r['parent_node_id'];
        }

        // Groups
        foreach ($this->db->fetchAll('SELECT user_group_id FROM ' . $this->db->quoteIdent($this->db->table('user_group'))) as $r) {
            $this->groupIds[] = (int) $r['user_group_id'];
        }

        // Global viewNode per group (xf_permission_entry)
        if ($this->db->tableExists('permission_entry')) {
            $sql = 'SELECT user_group_id, permission_value FROM '
                . $this->db->quoteIdent($this->db->table('permission_entry'))
                . " WHERE permission_group_id = 'general' AND permission_id = 'viewNode'";
            foreach ($this->db->fetchAll($sql) as $r) {
                $this->globalView[(int) $r['user_group_id']] = (string) $r['permission_value'];
            }
        }

        // Per-node view perms (group and user-level): viewNode is sufficient for visibility
        $sql = 'SELECT content_id, user_group_id, user_id, permission_value FROM '
            . $this->db->quoteIdent($this->db->table('permission_entry_content'))
            . " WHERE content_type = 'node' AND permission_id = 'viewNode'";
        foreach ($this->db->fetchAll($sql) as $r) {
            $nid = (int) $r['content_id'];
            $uid = (int) $r['user_id'];
            $val = (string) $r['permission_value'];
            if ($uid > 0) {
                $this->userNode[$nid][$uid] = $val;
            } else {
                $this->groupNode[$nid][(int) $r['user_group_id']] = $val;
            }
        }

        $this->loaded = true;
    }
}
