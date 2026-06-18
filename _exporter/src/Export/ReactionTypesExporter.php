<?php
/**
 * ReactionTypesExporter — xf_reaction (+ phrase titles) -> reaction_types.jsonl.
 *
 * Defines 6 reaction types for mapping on import:
 *   - flarum/likes: uses only "Like" (reaction_id 1) -> like
 *   - fof/reactions: uses all 6 (with emoji display)
 *
 * Titles are read from xf_phrase (reaction_title.{id}); the emoji is assigned
 * by the standard XF emojione order.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class ReactionTypesExporter extends AbstractExporter
{
    /** Standard XF emojione order (fallback emoji by reaction_id). */
    private const EMOJI = [1 => '👍', 2 => '❤️', 3 => '😄', 4 => '😮', 5 => '😢', 6 => '😡'];

    /** @var array<int,string>|null id => title (from phrase) */
    private ?array $titles = null;

    public function taskName(): string
    {
        return 'reaction_types';
    }

    public function outputFilename(): string
    {
        return 'reaction_types.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('reaction');
    }

    protected function baseSelect(): string
    {
        return 'SELECT reaction_id, reaction_score, display_order, text_color, active'
            . ' FROM ' . $this->db->quoteIdent($this->db->table('reaction'));
    }

    protected function keyExpression(): string
    {
        return 'reaction_id';
    }

    protected function keyColumn(): string
    {
        return 'reaction_id';
    }

    public function transform(array $row): ?array
    {
        $this->loadTitles();
        $id = (int) $row['reaction_id'];
        $score = (int) ($row['reaction_score'] ?? 0);

        return [
            'reaction_id' => $id,
            'title' => $this->titles[$id] ?? ('Reaction ' . $id),
            'emoji' => self::EMOJI[$id] ?? '👍',
            'score' => $score,
            'is_positive' => $score > 0,
            'display_order' => (int) ($row['display_order'] ?? 0),
            'active' => (int) ($row['active'] ?? 1) === 1,
            // Hint for the flarum/likes strategy: only "Like" (id 1) becomes a like.
            'likes_maps_to_like' => $id === 1,
        ];
    }

    private function loadTitles(): void
    {
        if ($this->titles !== null) {
            return;
        }
        $this->titles = [];
        if (!$this->db->tableExists('phrase')) {
            return;
        }
        $sql = 'SELECT title, phrase_text FROM ' . $this->db->quoteIdent($this->db->table('phrase'))
            . " WHERE title LIKE 'reaction_title.%'";
        foreach ($this->db->fetchAll($sql) as $r) {
            if (preg_match('/reaction_title\.(\d+)/', (string) $r['title'], $m)) {
                $id = (int) $m[1];
                // The first (master) title wins; do not overwrite with duplicates.
                if (!isset($this->titles[$id])) {
                    $this->titles[$id] = (string) $r['phrase_text'];
                }
            }
        }
    }
}
