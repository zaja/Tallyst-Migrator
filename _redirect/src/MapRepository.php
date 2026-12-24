<?php

declare(strict_types=1);

namespace Tallyst\XfRedirect;

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Guest;
use Illuminate\Database\ConnectionInterface;

/**
 * MapRepository — access to the map (xf_migration_map) + admin settings + live
 * Flarum lookups.
 *
 * The small part (meta/domains/paths/user exceptions) is loaded once per request (memo);
 * nodes and attachments are looked up individually.
 * Identity (thread/post/user/tag) is resolved directly from the live tables
 * because the importer preserves IDs (tag.id = node_id, post id = post id,
 * user id ≈ same). Admin settings (extra domains, fallback, canonical-host)
 * come from the Flarum settings.
 */
final class MapRepository
{
    public const PREFIX = 'tallyst-xf-redirect.';

    /** @var array{base_url:string,xf_per_page:int,domains:array<string,bool>,paths:array<int,string>,users:array<int,int>}|null */
    private ?array $memo = null;

    public function __construct(private SettingsRepositoryInterface $settings)
    {
    }

    private function db(): ConnectionInterface
    {
        return Discussion::query()->getConnection();
    }

    /** @return array{base_url:string,xf_per_page:int,domains:array<string,bool>,paths:array<int,string>,users:array<int,int>} */
    private function load(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        $base = '';
        $xfPerPage = 20;
        $domains = [];
        $paths = [];
        $users = [];

        if ($this->db()->getSchemaBuilder()->hasTable('xf_migration_map')) {
            $small = $this->db()->table('xf_migration_map')->whereIn('source_type', ['meta', 'domain', 'path', 'user_x']);
            foreach ($small->get() as $r) {
                $extra = $r->extra ? (array) json_decode((string) $r->extra, true) : [];
                switch ($r->source_type) {
                    case 'meta':
                        $base = rtrim((string) $r->target, '/');
                        $xfPerPage = (int) ($extra['xf_per_page'] ?? 20) ?: 20;
                        break;
                    case 'domain':
                        $domains[strtolower((string) $r->target)] = true;
                        break;
                    case 'path':
                        $paths[] = (string) $r->target;
                        break;
                    case 'user_x':
                        $users[(int) $r->source_id] = (int) $r->target;
                        break;
                }
            }
        }

        return $this->memo = [
            'base_url' => $base,
            'xf_per_page' => $xfPerPage,
            'domains' => $domains,
            'paths' => $paths,
            'users' => $users,
        ];
    }

    public function baseUrl(): string
    {
        return $this->load()['base_url'];
    }

    public function xfPerPage(): int
    {
        return $this->load()['xf_per_page'];
    }

    /** All own domains = from the map (import seed) + admin extras (settings). */
    private function allDomains(): array
    {
        $d = $this->load()['domains'];
        foreach ($this->extraDomains() as $h) {
            $d[$h] = true;
            $d[str_starts_with($h, 'www.') ? substr($h, 4) : 'www.' . $h] = true;
        }
        return $d;
    }

    /**
     * Old addresses from the admin settings, one per line: a domain with an
     * optional folder ("old.com", "https://old.com/community").
     *
     * @return array<int,array{host:string,path:string}>
     */
    private function extraAddresses(): array
    {
        $raw = (string) $this->settings->get(self::PREFIX . 'domains', '');
        $out = [];
        foreach (preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $a) {
            $p = parse_url(preg_match('#^https?://#i', $a) ? $a : 'http://' . $a);
            if (!empty($p['host'])) {
                $out[] = ['host' => strtolower($p['host']), 'path' => rtrim($p['path'] ?? '', '/')];
            }
        }
        return $out;
    }

    /** @return array<int,string> */
    private function extraDomains(): array
    {
        return array_column($this->extraAddresses(), 'host');
    }

    /** @return array<int,string> folders the old forum lived in, e.g. ['/community'] */
    public function oldPaths(): array
    {
        $paths = array_merge($this->load()['paths'], array_column($this->extraAddresses(), 'path'));
        return array_values(array_unique(array_filter($paths, static fn (string $p): bool => $p !== '')));
    }

    public function hasAnyDomains(): bool
    {
        return $this->allDomains() !== [];
    }

    public function isOwnHost(string $host): bool
    {
        return isset($this->allDomains()[strtolower($host)]);
    }

    public function newHost(): string
    {
        return (string) (parse_url($this->baseUrl(), PHP_URL_HOST) ?: '');
    }

    /** Fallback for the unresolvable: 'gone' (410) | 'home' | 'search'. */
    public function fallback(): string
    {
        $v = (string) $this->settings->get(self::PREFIX . 'fallback', 'gone');
        return in_array($v, ['gone', 'home', 'search'], true) ? $v : 'gone';
    }

    public function canonicalHost(): bool
    {
        return (bool) $this->settings->get(self::PREFIX . 'canonicalHost', false);
    }

    /** Reconciliation: xf_user_id → flarum_user_id (identity if there is no exception). */
    public function userFlarumId(int $xfId): int
    {
        return $this->load()['users'][$xfId] ?? $xfId;
    }

    // --- Live lookups (identity) ------------------------------------------

    public function discussionExists(int $id): bool
    {
        return $this->db()->table('discussions')->where('id', $id)->exists();
    }

    /** @return array{discussion_id:int,number:int}|null */
    public function postLocation(int $postId): ?array
    {
        $p = $this->db()->table('posts')->where('id', $postId)->first(['discussion_id', 'number']);
        return $p ? ['discussion_id' => (int) $p->discussion_id, 'number' => (int) $p->number] : null;
    }

    public function username(int $userId): ?string
    {
        $u = $this->db()->table('users')->where('id', $userId)->value('username');
        return $u !== null ? (string) $u : null;
    }

    /** node_id == tag_id (ID preservation); slug from the live tags table. */
    public function tagSlug(int $tagId): ?string
    {
        if (!$this->db()->getSchemaBuilder()->hasTable('tags')) {
            return null;
        }
        $s = $this->db()->table('tags')->where('id', $tagId)->value('slug');
        return $s !== null ? (string) $s : null;
    }

    /** XF forum URL name (/forums/name/) -> node id. */
    public function nodeIdByName(string $name): ?int
    {
        if ($name === '' || !$this->db()->getSchemaBuilder()->hasTable('xf_migration_map')) {
            return null;
        }
        $id = $this->db()->table('xf_migration_map')
            ->where('source_type', 'node')->where('target', $name)->value('source_id');
        return $id !== null ? (int) $id : null;
    }

    /** @return array{path:string,post_id:int}|null */
    public function attachment(int $id): ?array
    {
        if (!$this->db()->getSchemaBuilder()->hasTable('xf_migration_map')) {
            return null;
        }
        $r = $this->db()->table('xf_migration_map')
            ->where('source_type', 'attachment')->where('source_id', $id)->first(['target', 'extra']);
        if ($r === null) {
            return null;
        }
        $extra = (array) json_decode((string) $r->extra, true);
        return ['path' => (string) $r->target, 'post_id' => (int) ($extra['post_id'] ?? 0)];
    }

    /** Can a visitor who is not logged in see this post? */
    public function postIsPublic(int $postId): bool
    {
        return Post::query()->whereVisibleTo(new Guest())->where('posts.id', $postId)->exists();
    }

    /** fof/pages: page.id == node_id (ID preservation) -> slug. */
    public function pageSlug(int $id): ?string
    {
        if (!$this->db()->getSchemaBuilder()->hasTable('pages')) {
            return null;
        }
        $s = $this->db()->table('pages')->where('id', $id)->value('slug');
        return $s !== null ? (string) $s : null;
    }

    /** XF node_name == fof/pages slug -> confirm existence, return slug. */
    public function pageSlugByName(string $name): ?string
    {
        if ($name === '' || !$this->db()->getSchemaBuilder()->hasTable('pages')) {
            return null;
        }
        $s = $this->db()->table('pages')->where('slug', $name)->value('slug');
        return $s !== null ? (string) $s : null;
    }
}
