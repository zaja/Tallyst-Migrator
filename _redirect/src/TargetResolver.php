<?php

declare(strict_types=1);

namespace Tallyst\XfRedirect;

/**
 * TargetResolver — Match → ['status'=>301,'location'=>…] | ['status'=>410] | ['status'=>0].
 *
 * status 0 = pass-through (let Flarum respond with 404). 410 = known deleted.
 */
final class TargetResolver
{
    public function __construct(private MapRepository $map)
    {
    }

    /**
     * @param array{type:string,id?:int,name?:string,page?:int} $match
     * @return array{status:int,location?:string}
     */
    public function resolve(array $match): array
    {
        $base = $this->map->baseUrl();

        switch ($match['type']) {
            case 'home':
                return $this->to($base, '/');

            case 'thread':
                if (!$this->map->discussionExists($match['id'])) {
                    return $this->gone($base);
                }
                $path = '/d/' . $match['id'];
                if (!empty($match['page']) && $match['page'] > 1) {
                    $path .= '/' . max(1, ($match['page'] - 1) * $this->map->xfPerPage() + 1);
                }
                return $this->to($base, $path);

            case 'post':
                $loc = $this->map->postLocation($match['id']);
                if ($loc === null) {
                    return $this->gone($base);
                }
                return $this->to($base, '/d/' . $loc['discussion_id'] . '/' . $loc['number']);

            case 'node':
                $id = $match['id'] ?? $this->map->nodeIdByName($match['name'] ?? '');
                if ($id === null) {
                    return ['status' => 0]; // unknown name: may not be an old link at all
                }
                $slug = $this->map->tagSlug($id);
                if ($slug === null) {
                    return $this->gone($base);
                }
                return $this->to($base, '/t/' . $slug);

            case 'member':
                $username = $this->map->username($this->map->userFlarumId($match['id']));
                if ($username === null) {
                    return $this->gone($base);
                }
                return $this->to($base, '/u/' . rawurlencode($username));

            case 'page':
                $slug = isset($match['id'])
                    ? $this->map->pageSlug($match['id'])
                    : $this->map->pageSlugByName($match['name'] ?? '');
                if ($slug === null) {
                    return $this->gone($base);
                }
                return $this->to($base, '/p/' . $slug);

            case 'attachment':
                $file = $this->map->attachment($match['id']);
                if ($file === null) {
                    return $this->gone($base);
                }
                // Attachment ids are sequential, so never reveal the file address of
                // something a guest may not see. Send those to the post instead, where
                // Flarum checks permissions. 302: visibility can change.
                if (!$this->map->postIsPublic($file['post_id'])) {
                    $loc = $this->map->postLocation($file['post_id']);
                    return $loc === null
                        ? $this->gone($base)
                        : ['status' => 302, 'location' => $base . '/d/' . $loc['discussion_id'] . '/' . $loc['number']];
                }
                return $this->to($base, implode('/', array_map('rawurlencode', explode('/', $file['path']))));
        }

        return ['status' => 0];
    }

    /** @return array{status:int,location:string} */
    private function to(string $base, string $path): array
    {
        return ['status' => 301, 'location' => $base . $path];
    }

    /**
     * Unresolvable / deleted: according to the admin fallback.
     *  gone -> 410; home -> 302 to the home page; search -> 302 to search.
     * (302 because there is no permanent equivalent of this exact page.)
     * @return array{status:int,location?:string}
     */
    private function gone(string $base): array
    {
        switch ($this->map->fallback()) {
            case 'home':
                return ['status' => 302, 'location' => $base . '/'];
            case 'search':
                return ['status' => 302, 'location' => $base . '/?q='];
            default:
                return ['status' => 410];
        }
    }
}
