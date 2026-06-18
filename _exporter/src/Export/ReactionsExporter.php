<?php
/**
 * ReactionsExporter — xf_reaction_content -> reactions.jsonl (~305k).
 *
 * LOSSLESS: every "who reacted with what" record. content_type determines what
 * the reaction refers to (post / conversation_message / profile_post...).
 * The import picks the strategy (flarum/likes vs fof/reactions) based on
 * reaction_types.jsonl.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class ReactionsExporter extends AbstractExporter
{
    public function taskName(): string
    {
        return 'reactions';
    }

    public function outputFilename(): string
    {
        return 'reactions.jsonl';
    }

    public function total(): int
    {
        return $this->db->count('reaction_content');
    }

    protected function baseSelect(): string
    {
        return 'SELECT reaction_content_id, reaction_id, content_type, content_id,'
            . ' reaction_user_id, reaction_date, content_user_id'
            . ' FROM ' . $this->db->quoteIdent($this->db->table('reaction_content'));
    }

    protected function keyExpression(): string
    {
        return 'reaction_content_id';
    }

    protected function keyColumn(): string
    {
        return 'reaction_content_id';
    }

    public function transform(array $row): ?array
    {
        return [
            'reaction_content_id' => (int) $row['reaction_content_id'],
            'reaction_id' => (int) ($row['reaction_id'] ?? 1),
            'content_type' => (string) ($row['content_type'] ?? ''),
            'content_id' => (int) ($row['content_id'] ?? 0),
            'user_id' => (int) ($row['reaction_user_id'] ?? 0),
            'content_user_id' => (int) ($row['content_user_id'] ?? 0),
            'reaction_date' => (int) ($row['reaction_date'] ?? 0),
        ];
    }
}
