<?php

/**
 * End-to-end test: imports a small made-up forum and requests its old addresses.
 * Needs an empty dev forum. See dev/README.md.
 */

declare(strict_types=1);

const HOME = '/tmp/e2e';
const OLD = 'https://old-forum.test/community';
const NEW_URL = 'http://localhost:8080';

chdir('/var/www/flarum');
$c = (require 'config.php')['database'];
$pdo = new PDO("mysql:host={$c['host']};dbname={$c['database']};charset=utf8mb4", $c['username'], $c['password'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ((int) $pdo->query('SELECT COUNT(*) FROM discussions')->fetchColumn() > 0) {
    fwrite(STDERR, "The forum is not empty. Run flarum-reset first (it deletes the forum's content).\n");
    exit(2);
}

// ------------------------------------------------------------ sample export
exec('rm -rf ' . HOME);
mkdir(HOME . '/set/files/attachments/0', 0755, true);
mkdir(HOME . '/incoming', 0755, true);
$t = 1700000000;
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

$write = static function (string $file, array $rows): void {
    file_put_contents(HOME . "/set/$file.jsonl", implode('', array_map(
        static fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", $rows)));
};
$node = static fn (int $id, string $title, ?string $name, string $type, int $parent, int $depth) => [
    'node_id' => $id, 'title' => $title, 'description' => '', 'node_name' => $name, 'node_type_id' => $type,
    'parent_node_id' => $parent, 'display_order' => $id, 'display_in_list' => true, 'depth' => $depth, 'lft' => 0, 'rgt' => 0];
$user = static fn (int $id, string $name, string $sig = '') => [
    'user_id' => $id, 'username' => $name, 'email' => "user$id@example.com", 'user_group_id' => 2, 'secondary_group_ids' => [],
    'register_date' => $t, 'last_activity' => $t, 'is_banned' => false, 'user_state' => 'valid', 'signature' => $sig,
    'password' => ['hash_type' => 'bcrypt', 'password_hash' => password_hash('test', PASSWORD_BCRYPT)]];
$thread = static fn (int $id, int $node, string $title, int $first) => [
    'thread_id' => $id, 'node_id' => $node, 'title' => $title, 'user_id' => 2, 'post_date' => $t, 'last_post_date' => $t,
    'last_post_user_id' => 2, 'reply_count' => 1, 'first_post_id' => $first, 'state' => 'visible', 'is_locked' => false,
    'is_sticky' => false, 'discussion_type' => 'discussion'];
$post = static fn (int $id, int $thread, string $content) => [
    'post_id' => $id, 'thread_id' => $thread, 'user_id' => 2, 'post_date' => $t + $id, 'content' => $content,
    'state' => 'visible', 'edit_count' => 0, 'last_edit_date' => 0, 'last_edit_user_id' => 0];

$write('user_groups', [['user_group_id' => 2, 'title' => 'Registered', 'username_css' => ''],
    ['user_group_id' => 3, 'title' => 'Administrative', 'username_css' => ''], ['user_group_id' => 52, 'title' => 'Mechanics', 'username_css' => '']]);
$write('users', [$user(1, 'boss'), $user(2, 'marko', 'See ' . OLD . '/threads/first.10/'), $user(3, 'ana'),
    ['is_banned' => true] + $user(5, 'banned'), ['is_banned' => true, 'ban_end_date' => 1900000000] + $user(6, 'tempban'),
    ['secondary_group_ids' => [52, 3]] + $user(7, 'member52'), ['secondary_group_ids' => [3], 'is_admin' => true] + $user(8, 'realadmin'),
    $user(9, 'Admin'), ['user_state' => 'disabled'] + $user(10, 'disabled')]);
$write('nodes', [$node(1, 'Lounge', null, 'Forum', 0, 0), $node(101, 'Main', null, 'Category', 0, 0), $node(102, 'Tractors', 'tractors', 'Forum', 101, 1),
    $node(103, 'Staff', null, 'Forum', 0, 0), $node(104, 'Members', null, 'Forum', 0, 0), $node(105, 'Blocked', null, 'Forum', 0, 0)]);
$write('node_access', [['node_id' => 103, 'is_restricted' => true, 'view_allowed_groups' => [3, 52]],
    ['node_id' => 104, 'is_restricted' => false, 'view_allowed_groups' => [2, 3, 52], 'user_allow' => [], 'user_deny' => []],
    ['node_id' => 105, 'is_restricted' => true, 'view_allowed_groups' => [52], 'user_deny' => [3]]]);
$write('threads', [$thread(10, 102, 'First', 1001), $thread(11, 103, 'Secret', 1003),
    ['state' => 'moderated'] + $thread(12, 1, 'Awaiting approval', 1004), $thread(13, 1, 'Lounge talk', 1005), $thread(14, 104, 'Members only', 1007)]);
$write('posts', [
    $post(1001, 10, 'Hello'),
    $post(1002, 10, implode("\n\n", [
        'A ' . OLD . '/threads/first.10/post-1002, and',
        '**' . OLD . '/forums/tractors/**',
        'C ' . OLD . '/index.php?threads/first.10/',
        'D ' . OLD . '/threads/deleted.999/',
        'E https://other-site.test/threads/x.10/',
    ])),
    $post(1003, 11, 'Private [[XF_ATTACH:2]]'),
    ['state' => 'moderated'] + $post(1004, 12, 'Spam?'),
    $post(1005, 13, 'By @[[XF_USER:1|boss]]'),
    $post(1007, 14, 'Not for guests'),
    ['state' => 'moderated'] + $post(1006, 13, 'Unapproved reply'),
]);
$attachments = $files = [];
// 1: public post, 2: restricted forum, 3: private message
foreach ([1 => ['post', 1002], 2 => ['post', 1003], 3 => ['conversation_message', 501]] as $id => [$type, $content]) {
    $name = "$id-my photo č.png";
    file_put_contents(HOME . "/set/files/attachments/0/$name", $png);
    $attachments[] = ['attachment_id' => $id, 'data_id' => $id, 'content_type' => $type, 'content_id' => $content, 'user_id' => 2,
        'filename' => 'my photo č.png', 'file_size' => strlen($png), 'width' => 1, 'height' => 1, 'is_image' => true,
        'upload_date' => $t, 'target_filename' => $name];
    $files[] = ['attachment_id' => $id, 'staged_path' => "attachments/0/$name"];
}
$write('attachments', $attachments);
$write('files_attachments', $files);
$write('files_avatars', []);
$write('pages', [['node_id' => 104, 'node_name' => 'about', 'title' => 'About', 'content' => '<p>Hi</p>', 'content_format' => 'html',
    'publish_date' => $t, 'modified_date' => $t, 'callback_class' => '', 'callback_method' => '']]);
$write('conversations', [['conversation_id' => 50, 'title' => 'PM', 'user_id' => 2, 'start_date' => $t, 'reply_count' => 1,
    'last_message_date' => $t, 'last_message_id' => 501],
    // vBulletin style: the answer is a conversation of its own, and its id is out of order
    ['conversation_id' => 51, 'title' => 'Re: New *subject*', 'user_id' => 3, 'start_date' => $t + 9, 'reply_count' => 0, 'last_message_date' => $t + 9, 'last_message_id' => 502],
    ['conversation_id' => 52, 'title' => 'New *subject*', 'user_id' => 2, 'start_date' => $t + 5, 'reply_count' => 0, 'last_message_date' => $t + 5, 'last_message_id' => 503],
    ['conversation_id' => 53, 'title' => 'Welcome', 'user_id' => 1, 'start_date' => $t, 'reply_count' => 0, 'last_message_date' => $t, 'last_message_id' => 504]]);
$write('conversation_messages', [
    ['message_id' => 500, 'conversation_id' => 50, 'user_id' => 2, 'message_date' => $t, 'content' => 'PM ' . OLD . '/members/ana.3/'],
    ['message_id' => 501, 'conversation_id' => 50, 'user_id' => 3, 'message_date' => $t + 1, 'content' => 'Reply'],
    ['message_id' => 502, 'conversation_id' => 51, 'user_id' => 3, 'message_date' => $t + 9, 'content' => 'Latest'],
    ['message_id' => 503, 'conversation_id' => 52, 'user_id' => 2, 'message_date' => $t + 5, 'content' => 'See ' . OLD . '/members/ana.3/'],
    ['message_id' => 504, 'conversation_id' => 53, 'user_id' => 1, 'message_date' => $t, 'content' => 'Welcome!']]);
$write('conversation_recipients', [
    ['conversation_id' => 50, 'user_id' => 2, 'recipient_state' => 'active', 'last_read_date' => $t],
    ['conversation_id' => 50, 'user_id' => 3, 'recipient_state' => 'active', 'last_read_date' => $t + 1],
    ['conversation_id' => 51, 'user_id' => 2, 'recipient_state' => 'active', 'last_read_date' => 0],
    ['conversation_id' => 52, 'user_id' => 3, 'recipient_state' => 'active', 'last_read_date' => $t + 6],
    ['conversation_id' => 53, 'user_id' => 2, 'recipient_state' => 'active', 'last_read_date' => $t]]);
$write('reaction_types', [['reaction_id' => 1, 'title' => 'Like', 'is_positive' => true]]);
$write('reactions', [['reaction_id' => 1, 'content_type' => 'post', 'content_id' => 1001, 'user_id' => 3, 'reaction_date' => $t, 'is_positive' => true]]);
file_put_contents(HOME . '/set/manifest.json', json_encode(['source' => ['board_url' => OLD, 'messages_per_page' => 25]]));

$vol = HOME . '/incoming/vol_000_meta.tar';
exec('tar cf ' . $vol . ' -C ' . HOME . '/set .');
file_put_contents(HOME . '/incoming/export_manifest.json', json_encode(
    ['volumes' => [['name' => 'vol_000_meta.tar', 'sha256' => hash_file('sha256', $vol)]]]));

// ------------------------------------------------------------ run the importer
$failed = 0;
$check = static function (string $what, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? 'ok    ' : 'FAIL  ') . $what . ($ok || $detail === '' ? '' : "\n        $detail") . "\n";
    $failed += $ok ? 0 : 1;
};
foreach (['all', 'links', 'links'] as $cmd) { // links twice: it must be repeatable
    $out = [];
    exec('XFIM_HOME=' . HOME . " php _importer/run.php $cmd 2>&1", $out, $rc);
    $check("importer: $cmd", $rc === 0, implode("\n        ", array_slice($out, -15)));
    $output[$cmd] = implode("\n", $out);
}
$check('all points to the next step', str_contains($output['all'], 'run.php links'));
$check('map loaded into the extension', str_contains($output['links'], 'Redirects:     active'), $output['links']);
if ($failed) {
    exit(1);
}

// ------------------------------------------------------------ data
$one = static fn (string $sql) => (string) $pdo->query($sql)->fetchColumn();
foreach (['discussions' => 5, 'posts' => 7, 'fof_upload_files' => 3, 'dialogs' => 1, 'dialog_messages' => 4, 'post_likes' => 1, 'pages' => 1] as $table => $n) {
    $check("$table: $n", (int) $one("SELECT COUNT(*) FROM $table") === $n, $one("SELECT COUNT(*) FROM $table"));
}
$upl = static fn (string $table, int $id): int => substr_count($one("SELECT content FROM $table WHERE id = $id"), '<UPL-IMAGE-PREVIEW');
$check('attachment not in the text is shown below the post', $upl('posts', 1002) === 1);
$check('attachment in the text is shown once', $upl('posts', 1003) === 1);
$check('attachment of a private message is shown', $upl('dialog_messages', 501) === 1);
$check('messages of a pair are in order of time', $one('SELECT GROUP_CONCAT(id ORDER BY number) FROM dialog_messages WHERE dialog_id = 50') === '500,501,503,502');
$check('last message is the newest', $one('SELECT last_message_id FROM dialogs WHERE id = 50') === '502');
$check('unread message stays unread', $one('SELECT GROUP_CONCAT(last_read_message_id ORDER BY user_id) FROM dialog_user WHERE dialog_id = 50') === '503,502');
$pm = static fn (int $id): string => trim(html_entity_decode(strip_tags((string) preg_replace('~<[se]>.*?</[se]>~s', '', $one("SELECT content FROM dialog_messages WHERE id = $id")))));
$check('title above a new subject, also after links', str_starts_with($pm(503), 'New *subject*') && str_contains($pm(503), '/u/ana'), $pm(503));
$check('title is not repeated for a reply', $pm(502) === 'Latest', $pm(502));
$check('admin account kept', $one('SELECT username FROM users WHERE id = 1') === 'admin');
$check('XenForo user 1 imported under a new id', $one("SELECT id FROM users WHERE username = 'boss'") === '11');
$check('a member called Admin does not get the admin account', $one('SELECT email FROM users WHERE id = 1') === 'admin@example.com'
    && $one("SELECT COUNT(*) FROM users WHERE email = 'user9@example.com' AND id = 9") === '1'
    && $one('SELECT COUNT(*) FROM group_user WHERE user_id = 9 AND group_id = 1') === '0');
$until = static fn (string $name) => $one("SELECT suspended_until FROM users WHERE username = '$name'");
$check('disabled account cannot be used', str_starts_with($until('disabled'), '2099'));
$check('permanent ban', str_starts_with($until('banned'), '2099'));
$check('temporary ban keeps its end date', str_starts_with($until('tempban'), '2030-03-17'), $until('tempban'));
$check('no group id means banned', $until('member52') === '', $until('member52'));
$groups = static fn (string $name) => $one("SELECT GROUP_CONCAT(g.name_singular ORDER BY g.id) FROM group_user gu
    JOIN users u ON u.id = gu.user_id JOIN `groups` g ON g.id = gu.group_id WHERE u.username = '$name'");
$check('admin group without the admin flag gives no admin rights', $groups('member52') === 'Mechanics', $groups('member52'));
$check('real admin stays admin', $groups('realadmin') === 'Admin', $groups('realadmin'));
$check('XenForo forum 1 keeps its id', $one('SELECT slug FROM tags WHERE id = 1') === 'lounge');
$check('default tag still exists', $one("SELECT COUNT(*) FROM tags WHERE slug = 'general'") === '1');
$text = html_entity_decode(strip_tags($one('SELECT content FROM posts WHERE id = 1002')));
foreach ([
    'link followed by a comma' => 'A ' . NEW_URL . '/d/10/2, and',
    'bold forum link by name' => '**' . NEW_URL . '/t/tractors**',
    'index.php? link' => 'C ' . NEW_URL . '/d/10',
    'deleted thread left alone' => 'D ' . OLD . '/threads/deleted.999/',
    'other sites left alone' => 'E https://other-site.test/threads/x.10/',
] as $what => $needle) {
    $check("content: $what", str_contains($text, $needle), $text);
}
$check('content: private message', str_contains($one('SELECT content FROM dialog_messages WHERE id = 500'), NEW_URL . '/u/ana'));
$check('content: signature', str_contains($one("SELECT signature FROM users WHERE username = 'marko'"), NEW_URL . '/d/10'));

// ------------------------------------------------------------ old addresses over HTTP
$get = static function (string $path, string $host = 'old-forum.test'): array {
    $ch = curl_init('http://localhost' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ["Host: $host"]]);
    curl_exec($ch);
    return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), str_replace(NEW_URL, '', (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL))];
};
foreach ([
    ['/community/threads/first.10/', 301, '/d/10'],
    ['/community/threads/first.10/page-2', 301, '/d/10/26'],
    ['/community/threads/first.10/post-1002', 301, '/d/10/2'],
    ['/community/index.php?threads/first.10/', 301, '/d/10'],
    ['/community/showthread.php?t=10', 301, '/d/10'],
    ['/community/forums/tractors/', 301, '/t/tractors'],
    ['/community/forums/x.102/', 301, '/t/tractors'],
    ['/community/categories/main.101/', 301, '/t/main'],
    ['/community/members/ana.3/', 301, '/u/ana'],
    ['/community/members/boss.1/', 301, '/u/boss'],
    ['/community/pages/about/', 301, '/p/about'],
    ['/community/', 301, '/'],
    ['/community/threads/deleted.999/', 410, ''],
    ['/community/attachments/x.1/', 301, null],           // public: straight to the file
    ['/community/attachments/x.2/', 302, '/d/11/1'],      // restricted forum: to the post, never the file
    ['/community/attachments/x.3/', 410, ''],             // private message: nothing
] as [$path, $status, $target]) {
    [$s, $loc] = $get($path);
    $check("GET $path -> $status $target", $s === $status && ($target === null || $loc === $target), "$s $loc");
}
[, $file] = $get('/community/attachments/x.1/');
$check('redirected attachment downloads', $get($file, 'localhost:8080')[0] === 200, $file);
$check('Flarum home still works', $get('/', 'localhost:8080')[0] === 200);
$check('public discussion opens', $get('/d/13', 'localhost:8080')[0] === 200);
$perms = static fn (int $tag): string => (string) $one("SELECT GROUP_CONCAT(DISTINCT group_id ORDER BY group_id) FROM group_permission WHERE permission LIKE 'tag$tag.%'");
$mechanics = $one("SELECT id FROM `groups` WHERE name_singular = 'Mechanics'");
$check('staff forum: only the groups that saw it', $perms(103) === $mechanics, $perms(103));
$check('members forum: members see it and can reply', str_starts_with($perms(104), '3,')
    && $one("SELECT COUNT(*) FROM group_permission WHERE group_id = 3 AND permission IN ('tag104.viewForum', 'tag104.discussion.reply')") === '2', $perms(104));
$check('individually blocked members: admins only', $perms(105) === '' && $one('SELECT is_restricted FROM tags WHERE id = 105') === '1', $perms(105));
foreach ([11 => 'restricted', 12 => 'unapproved', 14 => 'members-only'] as $id => $what) {
    $check("$what discussion is not public", $get("/d/$id", 'localhost:8080')[0] === 404, (string) $get("/d/$id", 'localhost:8080')[0]);
}
$check('unapproved reply is not public', !str_contains((string) file_get_contents('http://localhost/api/posts?filter[discussion]=13'), 'Unapproved reply'));
$check('unknown host is ignored', $get('/community/threads/first.10/', 'someone-else.test')[0] === 404);

exec('rm -rf ' . HOME);
echo $failed ? "\n$failed FAILED\n" : "\nAll passed. Run flarum-reset to remove the sample forum.\n";
exit($failed ? 1 : 0);
