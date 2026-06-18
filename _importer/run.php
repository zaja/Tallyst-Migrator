<?php
/**
 * run.php — CLI entry point for the importer (Phase 2).
 *
 * Usage:
 *   php _importer/run.php status         show phase progress + audit
 *   php _importer/run.php all            run the entire import in order (skip done)
 *   php _importer/run.php groups         import groups (user_groups.jsonl)
 *   php _importer/run.php users          import users (users.jsonl)
 *   php _importer/run.php reset          delete import state (does NOT touch the Flarum database)
 *
 * Phases write to the Flarum database (additively). RECOMMENDATION: back up the
 * database before running write phases.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFIM\FlarumApp;
use XFIM\Import\AttachmentsImporter;
use XFIM\Import\AvatarsImporter;
use XFIM\Import\DialogsImporter;
use XFIM\Import\DiscussionsImporter;
use XFIM\Import\GroupsImporter;
use XFIM\Import\LikesImporter;
use XFIM\Import\PagesImporter;
use XFIM\Import\PostsImporter;
use XFIM\Import\RecountImporter;
use XFIM\Import\SignaturesImporter;
use XFIM\Import\TagsImporter;
use XFIM\Import\UsersImporter;
use XFIM\State;
use XFIM\Support\ContentRenderer;
use XFIM\Support\LinkRewriter;
use XFIM\Support\RedirectMap;

if (!XFIM_IS_CLI) {
    fwrite(STDERR, "run.php runs exclusively from the CLI.\n");
    exit(1);
}

brandBanner();

$cmd = $argv[1] ?? 'status';

$state = new State();

// Pre-check for all phases that read the blob: ensure the export is extracted.
// (recount does not read the blob; status/reset* do not need it.) If the blob is
// not ready but volumes are in incoming/, it automatically verifies (sha256) and
// extracts; if incoming/ is empty, it guides the user (interactively waits for
// Enter; non-TTY -> exits).
$blobCommands = ['all', 'groups', 'users', 'avatars', 'signatures', 'tags', 'pages',
    'discussions', 'attachments', 'posts', 'dialogs', 'likes'];
if (in_array($cmd, $blobCommands, true)) {
    ensureImportReady();
}

switch ($cmd) {
    case 'status':
        cmdStatus($state);
        break;

    case 'all':
        cmdAll($state);
        break;

    case 'groups':
        banner('GROUPS');
        (new GroupsImporter($state))->run();
        break;

    case 'users':
        banner('USERS');
        (new UsersImporter($state))->run();
        break;

    case 'avatars':
        banner('AVATARS');
        (new AvatarsImporter($state))->run();
        break;

    case 'signatures':
        banner('SIGNATURES');
        (new SignaturesImporter($state))->run();
        break;

    case 'tags':
        banner('TAGS');
        (new TagsImporter($state))->run();
        break;

    case 'pages':
        banner('PAGES');
        (new PagesImporter($state))->run();
        break;

    case 'discussions':
        banner('DISCUSSIONS');
        (new DiscussionsImporter($state))->run();
        break;

    case 'attachments':
        banner('ATTACHMENTS');
        (new AttachmentsImporter($state))->run();
        break;

    case 'posts':
        banner('POSTS');
        (new PostsImporter($state))->run();
        break;

    case 'dialogs':
        banner('DIALOGS');
        (new DialogsImporter($state))->run();
        break;

    case 'likes':
        banner('LIKES');
        (new LikesImporter($state))->run();
        break;

    case 'recount':
        banner('RECOUNT');
        (new RecountImporter($state))->run();
        break;

    case 'redirect-map':
        cmdRedirectMap($state, array_slice($argv, 2));
        break;

    case 'rewrite-links':
        banner('REWRITE-LINKS');
        cmdRewriteLinks($state);
        break;

    case 'reset':
        cmdReset();
        break;

    case 'reset-flarum':
        cmdResetFlarum($state, $argv[2] ?? '');
        break;

    case 'reset-posts':
        banner('RESET-POSTS');
        cmdResetPosts($state);
        break;

    default:
        fwrite(STDERR, "Unknown command: $cmd\n");
        fwrite(STDERR, "Available: status | all | groups | users | avatars | signatures | tags | pages | discussions | attachments | posts | dialogs | likes | recount | redirect-map | rewrite-links | reset-posts | reset | reset-flarum\n");
        exit(1);
}

exit(0);

// --------------------------------------------------------------------------

/**
 * Brand banner shown once at CLI startup. Big colored "Tallyst" in a terminal;
 * a clean one-liner when output is redirected (nohup/logs). Honors NO_COLOR.
 */
function brandBanner(): void
{
    $tty = defined('STDOUT') && (
        function_exists('stream_isatty') ? @stream_isatty(STDOUT)
        : (function_exists('posix_isatty') ? @posix_isatty(STDOUT) : false)
    );
    $sub = 'XenForo → Flarum Importer  ·  v' . XFIM_VERSION;

    if (!$tty) {
        fwrite(STDOUT, "Tallyst Importer — $sub\n\n");
        return;
    }

    $color = getenv('NO_COLOR') === false;
    $art = <<<'ART'
 _____     _ _           _
|_   _|_ _| | |_   _ ___| |_
  | |/ _` | | | | | / __| __|
  | | (_| | | | |_| \__ \ |_
  |_|\__,_|_|_|\__, |___/\__|
               |___/
ART;

    $g = $color ? "\033[1;32m" : '';   // bold green
    $d = $color ? "\033[2m"   : '';    // dim
    $r = $color ? "\033[0m"   : '';

    fwrite(STDOUT, "\n");
    foreach (explode("\n", $art) as $line) {
        fwrite(STDOUT, $g . $line . $r . "\n");
    }
    fwrite(STDOUT, $d . "  $sub" . $r . "\n\n");
}

function banner(string $phase): void
{
    fwrite(STDOUT, str_repeat('=', 60) . "\n");
    fwrite(STDOUT, "  XF -> Flarum import: phase $phase\n");
    fwrite(STDOUT, "  Home:  " . XFIM_HOME . "\n");
    fwrite(STDOUT, "  Blob:  " . XFIM_BLOB_DIR . "\n");
    fwrite(STDOUT, "  State: " . XFIM_STATE_DIR . "\n");
    fwrite(STDOUT, str_repeat('=', 60) . "\n");

    // Boot Flarum early so it reports an error early if something is missing.
    FlarumApp::boot();
}

/** Is the blob ready to read (extracted export -> users.jsonl exists). */
function importBlobReady(): bool
{
    return is_file(XFIM_BLOB_DIR . '/users.jsonl');
}

/**
 * Ensure the export is ready in blob/ before the import phases.
 *  - blob extracted                -> continue.
 *  - volumes in incoming/          -> verify sha256 + extract, then continue.
 *  - incoming/ empty, interactive  -> instructions + wait for Enter (re-check).
 *  - incoming/ empty, non-TTY      -> instructions + exit (so nohup does not hang).
 */
function ensureImportReady(): void
{
    if (importBlobReady()) {
        return;
    }
    $interactive = defined('STDIN') && function_exists('stream_isatty') && @stream_isatty(STDIN);

    while (!importBlobReady()) {
        $vols = glob(XFIM_INCOMING . '/vol_*.tar') ?: [];
        sort($vols);
        $manifest = XFIM_INCOMING . '/export_manifest.json';

        if ($vols !== [] && is_file($manifest)) {
            extractIncoming($vols, $manifest);
            if (importBlobReady()) {
                return;
            }
            fwrite(STDERR, "[XFIM] Extraction did not produce the expected JSONL files (no users.jsonl in blob/).\n");
            exit(1);
        }

        fwrite(STDOUT, "\n" . str_repeat('-', 60) . "\n");
        fwrite(STDOUT, "  Export not found. Upload the export set to:\n");
        fwrite(STDOUT, "    " . XFIM_INCOMING . "\n");
        fwrite(STDOUT, "  (files: vol_*.tar + export_manifest.json)\n");
        fwrite(STDOUT, str_repeat('-', 60) . "\n");

        if (!$interactive) {
            fwrite(STDERR, "Run the command again after uploading.\n");
            exit(1);
        }
        fwrite(STDOUT, "Press Enter to check (or 'q' + Enter to cancel): ");
        $line = strtolower(trim((string) fgets(STDIN)));
        if ($line === 'q') {
            fwrite(STDERR, "Aborted.\n");
            exit(1);
        }
    }
}

/**
 * Verify sha256 (from the manifest) and extract all volumes into blob/.
 *
 * @param array<int,string> $vols
 */
function extractIncoming(array $vols, string $manifestPath): void
{
    $man = json_decode((string) file_get_contents($manifestPath), true);
    $sha = [];
    foreach ((array) ($man['volumes'] ?? []) as $v) {
        if (isset($v['name'], $v['sha256'])) {
            $sha[(string) $v['name']] = strtolower((string) $v['sha256']);
        }
    }

    fwrite(STDOUT, "Found " . count($vols) . " volumes in incoming/. Verifying and extracting into blob/...\n");
    foreach ($vols as $vol) {
        $name = basename($vol);
        if (isset($sha[$name])) {
            fwrite(STDOUT, "  sha256 $name ... ");
            $calc = strtolower((string) hash_file('sha256', $vol));
            if ($calc !== $sha[$name]) {
                fwrite(STDERR, "MISMATCH (corrupted/incomplete upload) -> aborting.\n");
                exit(1);
            }
            fwrite(STDOUT, "ok\n");
        } else {
            fwrite(STDOUT, "  (no sha256 for $name in the manifest — skipping the check)\n");
        }

        fwrite(STDOUT, "  extracting $name ...\n");
        $out = [];
        $rc = 0;
        exec('tar xf ' . escapeshellarg($vol) . ' -C ' . escapeshellarg(XFIM_BLOB_DIR) . ' 2>&1', $out, $rc);
        if ($rc !== 0) {
            fwrite(STDERR, "  ERROR while extracting $name: " . implode("\n", $out) . "\n");
            exit(1);
        }
    }
    fwrite(STDOUT, "Extraction done.\n");
}

/**
 * Run the ENTIRE import in order (with dependencies). Skips phases that are
 * already 'done' (resume-friendly), stops at the first error (exception ->
 * global handler, exit 1). Re-running resumes from the first unfinished phase.
 */
function cmdAll(State $state): void
{
    // Order = dependencies: avatars/signatures after users; attachments BEFORE
    // posts (they embed uuid/url); dialogs/likes after posts; recount last.
    $phases = [
        new GroupsImporter($state),
        new UsersImporter($state),
        new AvatarsImporter($state),
        new SignaturesImporter($state),
        new TagsImporter($state),
        new PagesImporter($state),
        new DiscussionsImporter($state),
        new AttachmentsImporter($state),
        new PostsImporter($state),
        new DialogsImporter($state),
        new LikesImporter($state),
        new RecountImporter($state),
    ];

    $started = microtime(true);
    $ran = 0;
    $skipped = 0;
    foreach ($phases as $imp) {
        $name = $imp->name();
        $task = $state->getTask($name);
        if ($task !== null && $task['status'] === 'done') {
            fwrite(STDOUT, "[skip] $name — already done (processed=" . (int) $task['processed'] . ")\n");
            $skipped++;
            continue;
        }
        banner(strtoupper($name));
        $imp->run();
        $ran++;
    }

    $mins = round((microtime(true) - $started) / 60, 1);
    fwrite(STDOUT, "\n" . str_repeat('=', 60) . "\n");
    fwrite(STDOUT, "  ALL PHASES DONE — $ran run, $skipped skipped, {$mins} min.\n");
    fwrite(STDOUT, "  Check: php _importer/run.php status\n");
    fwrite(STDOUT, str_repeat('=', 60) . "\n");
}

function cmdStatus(State $state): void
{
    // Single import root + derived paths.
    $blobReady = is_file(XFIM_BLOB_DIR . '/users.jsonl');
    $incomingHasVols = is_dir(XFIM_INCOMING)
        && glob(XFIM_INCOMING . '/vol_*.tar') !== [];

    fwrite(STDOUT, "Import folder (XFIM_HOME):\n");
    fwrite(STDOUT, "  Home:     " . XFIM_HOME . (is_dir(XFIM_HOME) ? "" : " (MISSING)") . "\n");
    fwrite(STDOUT, "  Incoming: " . XFIM_INCOMING
        . ($incomingHasVols ? " (has vol_*.tar)" : " (empty)") . "\n");
    fwrite(STDOUT, "  Blob:     " . XFIM_BLOB_DIR
        . ($blobReady ? " (extracted)" : (is_dir(XFIM_BLOB_DIR) ? " (NOT extracted: no users.jsonl)" : " (MISSING)")) . "\n");
    fwrite(STDOUT, "  State:    " . XFIM_STATE_DIR . "\n");
    fwrite(STDOUT, "  Logs:     " . XFIM_LOG_DIR . "\n");
    if (!$blobReady) {
        fwrite(STDOUT, "\n  -> Put the export in incoming/ then extract into blob/:\n");
        fwrite(STDOUT, "     for v in " . XFIM_INCOMING . "/vol_*.tar; do tar xf \"\$v\" -C " . XFIM_BLOB_DIR . "; done\n");
    }
    fwrite(STDOUT, "\n");

    $tasks = $state->allTasks();
    if ($tasks === []) {
        fwrite(STDOUT, "No phases have been run.\n");
    } else {
        fwrite(STDOUT, sprintf("%-22s %-10s %12s %12s\n", 'PHASE', 'STATUS', 'PROCESSED', 'TOTAL'));
        fwrite(STDOUT, str_repeat('-', 60) . "\n");
        foreach ($tasks as $t) {
            fwrite(STDOUT, sprintf("%-22s %-10s %12d %12d\n",
                $t['name'], $t['status'], (int) $t['processed'], (int) $t['total']));
        }
    }

    foreach (['user' => 'user', 'group' => 'group', 'tag' => 'tag'] as $label => $type) {
        $n = $state->countMapped($type);
        if ($n > 0) {
            fwrite(STDOUT, "  idmap[$label] = $n\n");
        }
    }
    $na = $state->countAttachMap();
    if ($na > 0) {
        fwrite(STDOUT, "  attachmap = $na\n");
    }

    foreach (['users', 'avatars', 'signatures', 'tags', 'pages', 'discussions', 'attachments', 'posts', 'dialogs', 'likes'] as $channel) {
        $audit = $state->getAudit($channel);
        if ($audit !== []) {
            fwrite(STDOUT, "\nAudit [$channel]:\n");
            foreach ($audit as $a) {
                fwrite(STDOUT, sprintf("  %-28s %8d  %s\n", $a['tag'], (int) $a['count'], $a['reason']));
            }
        }
    }
}

/**
 * Emits flarum_import/redirects.jsonl (map for the premium redirect extension).
 * Run AFTER the import (needs the tags table + idmap 'user').
 */
/**
 * @param array<int,string> $args additional (old) domains; separated by space or comma
 */
function cmdRedirectMap(State $state, array $args = []): void
{
    FlarumApp::boot();
    // allow "a.com,b.com" and "a.com b.com"
    $extra = [];
    foreach ($args as $a) {
        foreach (explode(',', $a) as $d) {
            $d = trim($d);
            if ($d !== '') {
                $extra[] = $d;
            }
        }
    }
    $r = (new RedirectMap($state))->generate($extra);
    fwrite(STDOUT, "redirects.jsonl -> {$r['file']}\n");
    fwrite(STDOUT, sprintf(
        "  base_url=%s · domains=%d · nodes=%d (tag:%d skip:%d) · user exceptions=%d\n",
        $r['base_url'], $r['domains'], $r['nodes'], $r['node_tags'], $r['node_skipped'], $r['user_exceptions']
    ));
    if ($extra === []) {
        fwrite(STDOUT, "NOTE: when changing the domain, add the old domains, e.g.:\n");
        fwrite(STDOUT, "  php _importer/run.php redirect-map old-domain.com\n");
    }
}

/**
 * Rewrites INTERNAL XF links in posts and PM messages to Flarum URLs
 * (the same map as the redirect extension). Run AFTER the import. Domains are read
 * from redirects.jsonl -> run 'redirect-map' (with any old domains) first.
 */
function cmdRewriteLinks(State $state): void
{
    $db = FlarumApp::db();

    // Load domains + meta from redirects.jsonl.
    $mapFile = XFIM_HOME . '/redirects.jsonl';
    if (!is_file($mapFile)) {
        fwrite(STDERR, "No redirects.jsonl — run first: php _importer/run.php redirect-map [old-domains]\n");
        exit(1);
    }
    $hosts = [];
    $baseUrl = rtrim((string) (require XFIM_XF_ROOT . '/config.php')['url'] ?? '', '/');
    $perPage = 20;
    foreach (file($mapFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $r = json_decode($line, true);
        if (!is_array($r)) {
            continue;
        }
        if (($r['type'] ?? '') === 'domain' && !empty($r['host'])) {
            $hosts[] = (string) $r['host'];
        } elseif (($r['type'] ?? '') === 'meta') {
            $baseUrl = rtrim((string) ($r['new_base_url'] ?? $baseUrl), '/');
            $perPage = (int) ($r['xf_per_page'] ?? 20) ?: 20;
        }
    }
    if ($hosts === []) {
        fwrite(STDERR, "redirects.jsonl has no 'domain' rows.\n");
        exit(1);
    }

    // User reconciliation exceptions (xf != flarum) for /members links.
    $userExceptions = [];
    foreach ($state->getMap('user') as $xf => $fl) {
        if ((int) $xf !== (int) $fl) {
            $userExceptions[(int) $xf] = (int) $fl;
        }
    }

    $rewriter = new LinkRewriter($db, $hosts, $baseUrl, $perPage, $userExceptions);
    $renderer = new ContentRenderer(FlarumApp::formatter(), $state->getMap('user'), $state->getAttachMap());
    fwrite(STDOUT, "Domains: " . implode(', ', $hosts) . "\n");
    fwrite(STDOUT, "Target base: $baseUrl\n");

    // posts.jsonl -> posts.content
    $posts = rewriteContentFrom($db, 'posts.jsonl', 'posts', 'post_id', $rewriter, $renderer);
    // conversation_messages.jsonl -> dialog_messages.content
    $pms = rewriteContentFrom($db, 'conversation_messages.jsonl', 'dialog_messages', 'message_id', $rewriter, $renderer);
    // users.jsonl.signature -> users.signature (uvjetno: fof/signature)
    $sigs = rewriteSignatures($state, $db, $rewriter);

    fwrite(STDOUT, "\nDone: posts=$posts, PM messages=$pms, signatures=$sigs updated; links rewritten={$rewriter->rewritten}.\n");
}

/**
 * Rewrite internal links in signatures (users.jsonl.signature -> users.signature).
 * The signature is parsed through fof-signature.formatter (different from the post formatter).
 * Works ONLY if fof/signature is enabled. @return int number updated
 */
function rewriteSignatures(State $state, \Illuminate\Database\ConnectionInterface $db, LinkRewriter $rewriter): int
{
    $container = FlarumApp::boot();
    if (!$container->bound('fof-signature.formatter') || !$db->getSchemaBuilder()->hasColumn('users', 'signature')) {
        return 0;
    }
    $reader = new \XFIM\BlobReader('users.jsonl');
    if (!$reader->exists()) {
        return 0;
    }
    $formatter = $container->make('fof-signature.formatter');
    $userMap = $state->getMap('user');

    $updated = 0;
    $batch = [];
    $flush = function () use (&$batch, $db, &$updated): void {
        if ($batch === []) {
            return;
        }
        $db->transaction(function () use (&$batch, $db, &$updated): void {
            foreach ($batch as $id => $xml) {
                $updated += $db->table('users')->where('id', $id)->update(['signature' => $xml]);
            }
        });
        $batch = [];
    };
    foreach ($reader->each() as [, $row]) {
        $sig = trim((string) ($row['signature'] ?? ''));
        if ($sig === '' || !$rewriter->hasOwnLink($sig)) {
            continue;
        }
        $rewritten = $rewriter->rewrite($sig);
        if ($rewritten === $sig) {
            continue;
        }
        $flarumId = $userMap[(int) ($row['user_id'] ?? 0)] ?? null;
        if ($flarumId === null) {
            continue;
        }
        try {
            $batch[$flarumId] = $formatter->parse($rewritten, null, null);
        } catch (\Throwable $e) {
            continue;
        }
        if (count($batch) >= 100) {
            $flush();
        }
    }
    $flush();
    return $updated;
}

/**
 * Stream the source, rewrite internal links and re-render only the affected rows.
 * @return int number of updated rows
 */
function rewriteContentFrom(
    \Illuminate\Database\ConnectionInterface $db,
    string $jsonl,
    string $table,
    string $idKey,
    LinkRewriter $rewriter,
    ContentRenderer $renderer
): int {
    $reader = new \XFIM\BlobReader($jsonl);
    if (!$reader->exists()) {
        return 0;
    }
    $updated = 0;
    $batch = [];
    $flush = function () use (&$batch, $db, $table, &$updated): void {
        if ($batch === []) {
            return;
        }
        $db->transaction(function () use (&$batch, $db, $table, &$updated): void {
            foreach ($batch as $id => $xml) {
                $updated += $db->table($table)->where('id', $id)->update(['content' => $xml]);
            }
        });
        $batch = [];
    };
    foreach ($reader->each() as [, $row]) {
        $src = (string) ($row['content'] ?? '');
        if (!$rewriter->hasOwnLink($src)) {
            continue;
        }
        $rewritten = $rewriter->rewrite($src);
        if ($rewritten === $src) {
            continue; // no link was resolved
        }
        $batch[(int) $row[$idKey]] = $renderer->render($rewritten);
        if (count($batch) >= 200) {
            $flush();
        }
    }
    $flush();
    return $updated;
}

function cmdReset(): void
{
    $file = XFIM_STATE_DIR . '/import.sqlite';
    foreach ([$file, $file . '-wal', $file . '-shm'] as $f) {
        if (is_file($f)) {
            unlink($f);
        }
    }
    fwrite(STDOUT, "Import state deleted: $file\n");
    fwrite(STDOUT, "(The Flarum database was NOT touched.)\n");
}

/**
 * Targeted reset of ONLY the posts phase: empty the Flarum posts, set the
 * discussion pointers back to NULL and delete the posts task+audit from state.
 * Leaves users/tags/discussions/attachments untouched (idmap, attachmap).
 */
function cmdResetPosts(State $state): void
{
    $db = FlarumApp::db();
    $p = $db->getTablePrefix() . 'posts';

    $before = (int) $db->table('posts')->count();
    fwrite(STDOUT, "Posts in Flarum before reset: $before\n");

    // 1) NULL the discussion FK pointers (discussions.first/last_post_id -> posts.id),
    //    so deleting posts does not violate referential integrity.
    $db->table('discussions')->update([
        'first_post_id' => null,
        'last_post_id' => null,
        'last_post_number' => null,
    ]);
    fwrite(STDOUT, "Discussion pointers (first/last_post_id, last_post_number) -> NULL.\n");

    // 2) Empty posts. TRUNCATE is rejected because the table is referenced by an FK
    //    (discussions), so we temporarily disable the checks on this connection.
    $db->statement('SET FOREIGN_KEY_CHECKS=0');
    $db->statement("TRUNCATE TABLE $p");
    $db->statement('SET FOREIGN_KEY_CHECKS=1');
    fwrite(STDOUT, "Posts table emptied (TRUNCATE).\n");

    // 3) Reset state only for posts (task + audit). idmap/attachmap remain.
    $pdo = $state->pdo();
    $pdo->prepare('DELETE FROM tasks WHERE name = ?')->execute(['posts']);
    $pdo->prepare('DELETE FROM audit WHERE channel = ?')->execute(['posts']);
    fwrite(STDOUT, "State: posts task and audit deleted (idmap/attachmap untouched).\n");

    fwrite(STDOUT, "\nReady for re-import. Run:\n  php _importer/run.php posts\n");
}

/**
 * DESTRUCTIVE: clean Flarum for a clean import. Deletes ALL content (posts,
 * discussions, tags, attachments, PMs, reactions...) and ALL users EXCEPT id=1 (admin),
 * + media files (public/assets/files,avatars) + importer state.
 *
 * KEEPS: settings, groups, group_permission, api_keys, migrations (schema).
 * Requires confirmation: `reset-flarum --yes`. BACK UP FIRST (mysqldump)!
 */
function cmdResetFlarum(State $state, string $confirm): void
{
    // Tables that are completely emptied (content + per-user state/auth).
    $truncate = [
        // Content
        'posts', 'discussions', 'discussion_tag', 'discussion_user',
        'tags', 'tag_user',
        'post_likes', 'post_mentions_group', 'post_mentions_post',
        'post_mentions_tag', 'post_mentions_user', 'post_user', 'flags',
        // PM (flarum/messages)
        'dialogs', 'dialog_messages', 'dialog_user',
        'dialog_message_mentions_group', 'dialog_message_mentions_post',
        'dialog_message_mentions_tag', 'dialog_message_mentions_user',
        // Attachments (fof/upload) + other
        'fof_upload_files', 'fof_upload_downloads', 'fof_upload_file_posts',
        'fof_merge_discussions_redirections', 'recipients', 'notifications',
        // Auth/tokens/state (user 1 logs in again)
        'access_tokens', 'email_tokens', 'password_tokens', 'registration_tokens',
        'unsubscribe_tokens', 'login_providers', 'gdpr_erasure', 'gdpr_exports',
        'queue_jobs', 'queue_failed_jobs',
    ];

    if ($confirm !== '--yes') {
        fwrite(STDERR, "DESTRUCTIVE: deletes all content and all users except id=1, plus media files.\n");
        fwrite(STDERR, "KEEPS: settings, groups, group_permission, api_keys, migrations.\n");
        fwrite(STDERR, "Back up the database first (mysqldump)!\n");
        fwrite(STDERR, "To execute, run:\n  php _importer/run.php reset-flarum --yes\n");
        exit(1);
    }

    $db = FlarumApp::db();
    $schema = $db->getSchemaBuilder();

    fwrite(STDOUT, "Deleting Flarum content (keeping user id=1)...\n");
    $db->statement('SET FOREIGN_KEY_CHECKS=0');
    foreach ($truncate as $t) {
        if (!$schema->hasTable($t)) {
            continue;
        }
        $db->statement('TRUNCATE TABLE ' . $db->getTablePrefix() . $t);
        fwrite(STDOUT, "  truncate $t\n");
    }

    // All users except admin (id=1) + their memberships.
    $delUsers = $db->table('users')->where('id', '!=', 1)->delete();
    $db->table('group_user')->where('user_id', '!=', 1)->delete();
    fwrite(STDOUT, "  users deleted (except id=1): $delUsers\n");

    // Reset the admin's denormalized fields (the import will reconcile them).
    $reset = ['discussion_count' => 0, 'comment_count' => 0, 'avatar_url' => null];
    if ($schema->hasColumn('users', 'signature')) {
        $reset['signature'] = null;
    }
    $db->table('users')->where('id', 1)->update($reset);
    $db->statement('SET FOREIGN_KEY_CHECKS=1');

    // Media files.
    foreach (['public/assets/files', 'public/assets/avatars'] as $rel) {
        $dir = XFIM_XF_ROOT . '/' . $rel;
        $n = rrmContents($dir);
        fwrite(STDOUT, "  media files deleted in $rel: $n\n");
    }

    // Importer state (idmap/attachmap/tasks/audit) — clean slate.
    $file = XFIM_STATE_DIR . '/import.sqlite';
    foreach ([$file, $file . '-wal', $file . '-shm'] as $f) {
        if (is_file($f)) {
            unlink($f);
        }
    }
    fwrite(STDOUT, "  importer state deleted: $file\n");

    fwrite(STDOUT, "\nDone. The database is clean (user id=1 remains). Ready for a clean import.\n");
}

/** Recursively delete the CONTENTS of a directory (not the dir itself). Returns the number of deleted files. */
function rrmContents(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $count = 0;
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        /** @var \SplFileInfo $item */
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            if (@unlink($item->getPathname())) {
                $count++;
            }
        }
    }
    return $count;
}
