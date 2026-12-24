<?php
/**
 * Support\LinkRewriter — rewrites INTERNAL XF links in content (own domains)
 * into Flarum URLs. External domains are left untouched.
 *
 *   https://old-domain/threads/x.123/        -> {new_base}/d/123
 *   …/threads/x.123/post-456                 -> {new_base}/d/{disc}/{number}
 *   …/posts/456/                             -> {new_base}/d/{disc}/{number}
 *   …/forums/x.96/                           -> {new_base}/t/{slug}
 *   …/members/x.1/                           -> {new_base}/u/{username}
 *
 *   …/categories/x.5/, …/forums/name/        -> {new_base}/t/{slug}
 *   …/index.php?threads/x.123/               -> same, for forums without friendly URLs
 *
 * Resolution is from the LIVE Flarum database (identity: tag.id=node_id, disc id=thread id,
 * post id=post id). What cannot be resolved (e.g. a deleted thread) is left as the old
 * value -> the redirect extension still catches it on click. An absolute new URL is
 * clickable both as a bare address (auto-link) and as [text](url).
 */

declare(strict_types=1);

namespace XFIM\Support;

use Illuminate\Database\ConnectionInterface;

final class LinkRewriter
{
    private ConnectionInterface $db;
    private string $hostAlt;
    private string $xfRe = '';
    private string $vbRe = '';
    private string $baseUrl;
    private int $perPage;
    /** @var array<int,int> xf_user_id => flarum_user_id (reconciliation exceptions) */
    private array $userExceptions;
    /** @var array<int,string> tag_id => slug */
    private array $tagSlug = [];
    /** @var array<string,int> forum URL name => node_id */
    private array $nodeNames;
    /** @var array<int,bool> discussion id set */
    private array $discs = [];

    public int $rewritten = 0;

    /**
     * @param array<int,string> $hosts own domains (old + new, www is normalized)
     * @param array<int,int> $userExceptions
     * @param array<int,string> $oldPaths folders the old forum lived in, e.g. ['/community']
     * @param array<string,int> $nodeNames forum URL name => node_id
     */
    public function __construct(ConnectionInterface $db, array $hosts, string $baseUrl, int $perPage, array $userExceptions = [], array $oldPaths = [], array $nodeNames = [])
    {
        $this->nodeNames = $nodeNames;
        $this->db = $db;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->perPage = $perPage > 0 ? $perPage : 20;
        $this->userExceptions = $userExceptions;

        $norm = [];
        foreach ($hosts as $h) {
            $h = strtolower(trim($h));
            if ($h === '') {
                continue;
            }
            if (str_starts_with($h, 'www.')) {
                $h = substr($h, 4);
            }
            $norm[$h] = true;
        }
        $this->hostAlt = implode('|', array_map('preg_quote', array_keys($norm)));
        if ($this->hostAlt !== '') {
            $h = '~https?://(?:www\.)?(?:' . $this->hostAlt . ')';
            $folder = $oldPaths === [] ? '' : '(?:' . implode('|', array_map(static fn ($p) => preg_quote($p, '~'), $oldPaths)) . ')?';
            // XF path forms, with or without index.php?
            $this->xfRe = $h . $folder . '/(?:index\.php\?)?((?:threads|posts|forums|categories|members)/[^\s"\'\)\]<>]+)~i';
            // vBulletin legacy: showthread.php?t/p, forumdisplay.php?f, member.php?u
            $this->vbRe = $h . '/(?:[^\s"\'<>?]*?/)?(showthread|forumdisplay|member)\.php\?([^\s"\'<>\)\]]*)~i';
        }

        foreach ($db->table('tags')->get(['id', 'slug']) as $t) {
            $this->tagSlug[(int) $t->id] = (string) $t->slug;
        }
        foreach ($db->table('discussions')->pluck('id') as $id) {
            $this->discs[(int) $id] = true;
        }
    }

    /** Quick check whether the content has any own internal link at all (XF or vB form). */
    public function hasOwnLink(string $s): bool
    {
        return ($this->xfRe !== '' && preg_match($this->xfRe, $s) === 1)
            || ($this->vbRe !== '' && preg_match($this->vbRe, $s) === 1);
    }

    /** Return the content with resolvable internal links rewritten (XF + vB). */
    public function rewrite(string $s): string
    {
        if ($this->xfRe === '') {
            return $s;
        }
        // XF path forms
        if (preg_match($this->xfRe, $s)) {
            $s = preg_replace_callback($this->xfRe, function (array $m): string {
                // Punctuation and Markdown markers after the link are not part of it
                preg_match('~^(.*?)([.,;:!?*_|]*)$~s', $m[1], $x);
                $flarum = $this->resolvePath('/' . $x[1]);
                if ($flarum === null) {
                    return $m[0];
                }
                $this->rewritten++;
                return $this->baseUrl . $flarum . $x[2];
            }, $s) ?? $s;
        }
        // vBulletin legacy forms
        if (preg_match($this->vbRe, $s)) {
            $s = preg_replace_callback($this->vbRe, function (array $m): string {
                $flarum = $this->resolveVb($m[1], $m[2]);
                if ($flarum === null) {
                    return $m[0];
                }
                $this->rewritten++;
                return $this->baseUrl . $flarum;
            }, $s) ?? $s;
        }
        return $s;
    }

    /** vB legacy: showthread.php?t/p, forumdisplay.php?f, member.php?u -> Flarum path | null. */
    private function resolveVb(string $script, string $query): ?string
    {
        parse_str(str_replace('&amp;', '&', $query), $q);
        switch (strtolower($script)) {
            case 'showthread':
                if (!empty($q['p'])) {
                    return $this->post((int) $q['p']);
                }
                if (!empty($q['t'])) {
                    return $this->thread((int) $q['t'], 0);
                }
                return null;
            case 'forumdisplay':
                $f = (int) ($q['f'] ?? 0);
                return ($f > 0 && isset($this->tagSlug[$f])) ? '/t/' . $this->tagSlug[$f] : null;
            case 'member':
                return !empty($q['u']) ? $this->member((int) $q['u']) : null;
        }
        return null;
    }

    private function resolvePath(string $path): ?string
    {
        if (preg_match('#^/threads/(?:[^/]*\.)?(\d+)(/.*)?$#', $path, $m)) {
            $rest = $m[2] ?? '';
            if (preg_match('~[/#]post-(\d+)~', $rest, $x)) {
                return $this->post((int) $x[1]);
            }
            if (preg_match('#/page-(\d+)#', $rest, $x)) {
                return $this->thread((int) $m[1], (int) $x[1]);
            }
            return $this->thread((int) $m[1], 0);
        }
        if (preg_match('#^/posts/(\d+)#', $path, $m)) {
            return $this->post((int) $m[1]);
        }
        if (preg_match('#^/(?:forums|categories)/(?:[^/]*\.)?(\d+)(?:/|$)#', $path, $m)) {
            return isset($this->tagSlug[(int) $m[1]]) ? '/t/' . $this->tagSlug[(int) $m[1]] : null;
        }
        if (preg_match('#^/(?:forums|categories)/([^/.]+)(?:/|$)#', $path, $m)) {
            $id = $this->nodeNames[rawurldecode($m[1])] ?? 0;
            return isset($this->tagSlug[$id]) ? '/t/' . $this->tagSlug[$id] : null;
        }
        if (preg_match('#^/members/(?:[^/]*\.)?(\d+)#', $path, $m)) {
            return $this->member((int) $m[1]);
        }
        return null;
    }

    private function thread(int $id, int $page): ?string
    {
        if (!isset($this->discs[$id])) {
            return null;
        }
        $p = '/d/' . $id;
        if ($page > 1) {
            $p .= '/' . max(1, ($page - 1) * $this->perPage + 1);
        }
        return $p;
    }

    private function post(int $pid): ?string
    {
        $r = $this->db->table('posts')->where('id', $pid)->first(['discussion_id', 'number']);
        return $r ? '/d/' . (int) $r->discussion_id . '/' . (int) $r->number : null;
    }

    private function member(int $uid): ?string
    {
        $fid = $this->userExceptions[$uid] ?? $uid;
        $u = $this->db->table('users')->where('id', $fid)->value('username');
        return $u !== null ? '/u/' . rawurlencode((string) $u) : null;
    }
}
