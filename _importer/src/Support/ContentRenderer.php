<?php
/**
 * Support\ContentRenderer — resolving XF placeholders + TextFormatter parse.
 *
 * Shared between 'posts' and 'dialogs' (PM): the exporter provides Markdown source
 * with placeholders, which here we convert into Flarum equivalents, then pass through
 * the Flarum TextFormatter -> XML that is stored in *.content.
 *
 *  - [[XF_USER:id|name]]   -> @"name"#{flarumId}  (Flarum mention)
 *  - [[XF_ATTACH:id]]      -> fof/upload BBCode ([upl-image-preview]/[upl-text-preview])
 *  - [[XF_MEDIA:site:id]]  -> clickable URL (youtube/vimeo/...)
 *
 * The counters (missingAttach/unmappedUser/parseFail) are public so the phase can
 * aggregate them into the audit.
 */

declare(strict_types=1);

namespace XFIM\Support;

use Flarum\Formatter\Formatter;

final class ContentRenderer
{
    private Formatter $formatter;
    /** @var array<int,int> xf_user_id => flarum_id */
    private array $userMap;
    /** @var array<int,array{uuid:string,url:string,is_image:int,name:string}> */
    private array $attachMap;

    public int $missingAttach = 0;
    public int $unmappedUser = 0;
    public int $parseFail = 0;
    public int $addedAttach = 0;

    /**
     * @param array<int,int> $userMap
     * @param array<int,array{uuid:string,url:string,is_image:int,name:string}> $attachMap
     */
    public function __construct(Formatter $formatter, array $userMap, array $attachMap)
    {
        $this->formatter = $formatter;
        $this->userMap = $userMap;
        $this->attachMap = $attachMap;
    }

    /**
     * Resolve placeholders and parse Markdown -> XML for *.content.
     *
     * @param array<int,int> $attachments ids of the attachments of this post or message.
     *        XF shows those that are not in the text below it, so they are added at the end.
     */
    public function render(string $content, array $attachments = []): string
    {
        $below = '';
        foreach ($attachments as $id) {
            if (isset($this->attachMap[$id]) && !preg_match('/\[\[XF_ATTACH:' . $id . '[|\]]/', $content)) {
                $below .= "\n[[XF_ATTACH:$id]]";
                $this->addedAttach++;
            }
        }
        if ($below !== '') {
            $content = ltrim(rtrim($content) . "\n" . $below);
        }
        $content = $this->unwrapLinkedImages($content);
        $content = $this->dedentImageLines($content);
        $content = $this->resolvePlaceholders($content);
        try {
            return $this->formatter->parse($content, null, null);
        } catch (\Throwable $e) {
            $this->parseFail++;
            // Fallback: store as plain (escaped) text so the row does not stay empty.
            return '<t><p>' . htmlspecialchars($content, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</p></t>';
        }
    }

    /**
     * Linked image [![alt](img)](link) -> ![alt](img).
     *
     * The old forum often wrapped [IMG] inside [URL] (an image linking to a hosting
     * page), which the exporter produces as [![](img)](link). Flarum Litedown parses
     * the outer [...](link) as a link and leaves the inner image as text (the image is
     * NOT rendered). We remove the outer link and keep the image; the lightbox
     * (flectar-fancybox) still provides zoom. Payoff: ~81k images in ~30k posts work.
     */
    private function unwrapLinkedImages(string $s): string
    {
        if (!str_contains($s, '[![')) {
            return $s;
        }
        return preg_replace('/\[(!\[[^\]]*\]\([^)]*\))\]\([^)]*\)/', '$1', $s) ?? $s;
    }

    /**
     * Remove the leading indentation from lines that contain ONLY an image.
     *
     * Old content sometimes had images on indented lines (4+ spaces), which
     * Litedown interprets as an indented code block, so ![](url) renders as text.
     * A line that is only an image never needs indentation -> we de-indent it so it
     * renders as an image. (Runs AFTER unwrapLinkedImages, to also catch former
     * linked images that ended up as ![](url).)
     */
    private function dedentImageLines(string $s): string
    {
        if (!str_contains($s, '![')) {
            return $s;
        }
        return preg_replace('/^[ \t]+(!\[[^\]]*\]\([^)]*\))[ \t]*$/m', '$1', $s) ?? $s;
    }

    private function resolvePlaceholders(string $s): string
    {
        if (!str_contains($s, '[[XF_')) {
            return $s;
        }

        $s = preg_replace_callback('/\[\[XF_USER:(\d+)\|([^\]]*)\]\]/', function (array $m): string {
            $xf = (int) $m[1];
            $name = str_replace('"', '', ltrim(trim($m[2]), '@'));
            $fid = $this->userMap[$xf] ?? null;
            if ($fid === null || $name === '') {
                $this->unmappedUser++;
                return $name !== '' ? '@' . $name : '';
            }
            return '@"' . $name . '"#' . $fid;
        }, $s) ?? $s;

        $s = preg_replace_callback('/\[\[XF_ATTACH:(\d+)(?:\|[^\]]*)?\]\]/', function (array $m): string {
            $aid = (int) $m[1];
            $a = $this->attachMap[$aid] ?? null;
            if ($a === null) {
                $this->missingAttach++;
                return '';
            }
            if ($a['is_image'] === 1) {
                $alt = preg_replace('/[\r\n\[\]]+/', '', $a['name']) ?? '';
                $alt = trim(preg_replace('/\s+/', '_', $alt) ?? '');
                if ($alt === '') {
                    $alt = 'image';
                }
                return '[upl-image-preview uuid=' . $a['uuid'] . ' url=' . $a['url']
                    . ' alt=' . $alt . ' thumbnail_url=' . $a['url'] . ']';
            }
            $name = trim(preg_replace('/[\r\n]+/', ' ', $a['name']) ?? '');
            if ($name === '') {
                $name = 'attachment';
            }
            return '[upl-text-preview uuid=' . $a['uuid'] . ' url=' . $a['url']
                . ' has_snippet=false]' . $name . '[/upl-text-preview]';
        }, $s) ?? $s;

        $s = preg_replace_callback('/\[\[XF_MEDIA:([a-z0-9_]+):([^\]]+)\]\]/i', static function (array $m): string {
            $site = strtolower($m[1]);
            $id = trim($m[2]);
            return match ($site) {
                'youtube' => 'https://www.youtube.com/watch?v=' . $id,
                'vimeo' => 'https://vimeo.com/' . $id,
                'dailymotion' => 'https://www.dailymotion.com/video/' . $id,
                'facebook' => 'https://www.facebook.com/watch/?v=' . $id,
                default => $id,
            };
        }, $s) ?? $s;

        return $s;
    }
}
