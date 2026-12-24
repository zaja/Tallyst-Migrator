<?php
/**
 * Support\DialogPlan — which XF conversations become which Flarum dialog.
 *
 * All conversations between the same two people become one dialog, in order of time.
 * Forums that came to XF from vBulletin have every single message, replies included,
 * as a conversation of its own, so "has a reply" can only be judged for the pair.
 *
 *  - both wrote at least once -> one dialog with all their messages
 *  - only one of them ever wrote -> skipped (mostly welcome and bulk messages)
 *  - fewer or more than two people -> skipped
 *
 * The plan depends only on the export and the user map, so the import, a resumed
 * import and `links` all get the same one.
 */

declare(strict_types=1);

namespace XFIM\Support;

use XFIM\BlobReader;

final class DialogPlan
{
    /** Reply and forward markers in front of a title. */
    private const PREFIX = '/^\s*(?:re|aw|antw|sv|vs|odg|одг|odp|fw|fwd|wg|proslijedi|proslijediti|prosledi)\s*(?:\[\d+\])?\s*:\s*/iu';

    /** @var array<int,array{users:array<int,int>,start:int,read:array<int,int>,read_at:array<int,int>}> dialog id => data */
    public array $dialogs = [];
    /** @var array<int,int> conversation_id => dialog id */
    public array $dialogOf = [];
    /** @var array<int,int> message_id => number in the dialog */
    public array $numberOf = [];
    /** @var array<int,string> message_id => title shown above it */
    private array $titleOf = [];

    public int $merged = 0;
    public int $oneWay = 0;
    public int $tooFew = 0;
    public int $tooMany = 0;
    public int $deleted = 0;

    /** @param array<int,int> $userMap xf_user_id => flarum_user_id */
    public function __construct(array $userMap)
    {
        $recipients = [];
        foreach ((new BlobReader('conversation_recipients.jsonl'))->each() as [, $r]) {
            $recipients[(int) $r['conversation_id']][(int) $r['user_id']] =
                [(int) ($r['last_read_date'] ?? 0), strncmp((string) ($r['recipient_state'] ?? ''), 'deleted', 7) === 0];
        }

        // Conversations by pair of Flarum users
        $pairs = $info = [];
        foreach ((new BlobReader('conversations.jsonl'))->each() as [, $c]) {
            $id = (int) $c['conversation_id'];
            $starter = (int) ($c['user_id'] ?? 0);
            $users = $read = [];
            foreach ([$starter => [PHP_INT_MAX, false]] + ($recipients[$id] ?? []) as $xf => $r) {
                $user = $userMap[$xf] ?? null;
                if ($user !== null) {
                    $users[$user] = $user;
                    // The starter is often not among the recipients: assume they read everything
                    [$date, $gone] = $recipients[$id][$xf] ?? $r;
                    $read[$user] = max($read[$user] ?? 0, $date);
                    $this->deleted += $gone ? 1 : 0;
                }
            }
            if (count($users) !== 2) {
                count($users) < 2 ? $this->tooFew++ : $this->tooMany++;
                continue;
            }
            sort($users);
            $pairs[implode('-', $users)][] = $id;
            $info[$id] = ['title' => (string) ($c['title'] ?? ''), 'start' => (int) ($c['start_date'] ?? 0), 'read' => $read];
        }
        unset($recipients);

        // Messages of those conversations: [date, message id, sender]
        $messages = [];
        foreach ((new BlobReader('conversation_messages.jsonl'))->each() as [, $m]) {
            $id = (int) $m['conversation_id'];
            if (isset($info[$id])) {
                $messages[$id][] = [(int) ($m['message_date'] ?? 0), (int) $m['message_id'], $userMap[(int) ($m['user_id'] ?? 0)] ?? 0];
            }
        }

        foreach ($pairs as $pair => $ids) {
            $users = array_map('intval', explode('-', (string) $pair));
            $all = [];
            foreach ($ids as $id) {
                foreach ($messages[$id] ?? [] as $m) {
                    $all[] = [...$m, $id];
                }
            }
            if (count(array_intersect($users, array_column($all, 2))) < 2) {
                $this->oneWay += count($ids);
                continue;
            }
            sort($all);
            $dialog = min($ids);
            $this->merged += count($ids) - 1;

            $shown = '';
            $seen = [];
            foreach ($all as $i => [, $messageId, , $id]) {
                $this->numberOf[$messageId] = $i + 1;
                $this->dialogOf[$id] = $dialog;
                if (!isset($seen[$id])) {
                    $seen[$id] = true;
                    $title = self::plainTitle($info[$id]['title']);
                    if ($title !== '' && mb_strtolower($title) !== $shown) {
                        $this->titleOf[$messageId] = $title;
                        $shown = mb_strtolower($title);
                    }
                }
            }

            $read = $readAt = [];
            foreach ($users as $user) {
                $read[$user] = $readAt[$user] = 0;
                // The last message, or the one before the newest unread part
                foreach (array_reverse($all) as [$date, $messageId, $sender, $id]) {
                    if ($sender === $user || ($info[$id]['read'][$user] ?? 0) >= $date) {
                        $read[$user] = $messageId;
                        $readAt[$user] = $date;
                        break;
                    }
                }
            }
            $this->dialogs[$dialog] = ['users' => $users, 'start' => min(array_map(static fn ($id) => $info[$id]['start'], $ids)),
                'read' => $read, 'read_at' => $readAt];
        }
    }

    /** The message with the conversation title above it, where the subject changes. */
    public function withTitle(int $messageId, string $content): string
    {
        if (!isset($this->titleOf[$messageId])) {
            return $content;
        }
        return '**' . addcslashes($this->titleOf[$messageId], '\\`*_[]<>#~|@') . "**\n\n" . $content;
    }

    private static function plainTitle(string $title): string
    {
        do {
            $before = $title;
            $title = preg_replace(self::PREFIX, '', $title) ?? $title;
        } while ($title !== $before);
        return trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
    }
}
