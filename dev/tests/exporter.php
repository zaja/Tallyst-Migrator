<?php

/**
 * Runs the parts of the exporter that can be checked without XenForo, against
 * a few hand-made xf_ tables in a separate database. See dev/README.md.
 */

declare(strict_types=1);

$root = '/tmp/xf-test/forum';
exec('rm -rf /tmp/xf-test');
mkdir("$root/src", 0755, true);
exec("cp -r /var/www/exporter_src $root/_exporter"); // the exporter finds XenForo next to itself
file_put_contents("$root/src/config.php", '<?php $config["db"] = ["host" => "db", "dbname" => "xenforo_test", "username" => "root", "password" => "root"];');

$pdo = new PDO('mysql:host=db', 'root', 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP DATABASE IF EXISTS xenforo_test; CREATE DATABASE xenforo_test CHARACTER SET utf8mb4; USE xenforo_test;
    CREATE TABLE xf_user (user_id INT PRIMARY KEY, username VARCHAR(50), is_banned TINYINT, is_admin TINYINT);
    CREATE TABLE xf_user_authenticate (user_id INT PRIMARY KEY, scheme_class VARCHAR(80), data MEDIUMBLOB);
    CREATE TABLE xf_user_profile (user_id INT PRIMARY KEY, signature TEXT);
    CREATE TABLE xf_user_ban (user_id INT PRIMARY KEY, ban_user_id INT, ban_date INT, end_date INT);
    CREATE TABLE xf_option (option_id VARBINARY(50) PRIMARY KEY, option_value MEDIUMBLOB);
    INSERT INTO xf_user VALUES (1, "ok", 0, 1), (2, "forever", 1, 0), (3, "temporary", 1, 0);
    INSERT INTO xf_user_ban VALUES (2, 1, 1700000000, 0), (3, 1, 1700000000, 1900000000);
    INSERT INTO xf_option VALUES ("boardUrl", "https://old-forum.test/community"), ("messagesPerPage", "25")');

require "$root/_exporter/bootstrap.php";
$db = new XFFM\Database(XFFM\Config::load());
$state = new XFFM\State();

$failed = 0;
$check = static function (string $what, $actual, $expected) use (&$failed): void {
    $ok = $actual === $expected;
    echo ($ok ? 'ok    ' : 'FAIL  ') . $what . ($ok ? '' : ': ' . var_export($actual, true)) . "\n";
    $failed += $ok ? 0 : 1;
};
$users = static function () use ($db, $state): array {
    $exporter = new XFFM\Export\UsersExporter($db, $state);
    return array_map([$exporter, 'transform'], $exporter->fetchRows(0, 10));
};

$rows = $users();
$check('all users exported once', array_column($rows, 'user_id'), [1, 2, 3]);
$check('banned flag', array_column($rows, 'is_banned'), [false, true, true]);
$check('ban end dates', array_column($rows, 'ban_end_date'), [0, 0, 1900000000]);

$manifest = new ReflectionMethod(XFFM\Blob\Builder::class, 'buildRichManifest');
$source = $manifest->invoke(new XFFM\Blob\Builder($db, $state), '/tmp')['source'];
$check('old forum address', $source['board_url'], 'https://old-forum.test/community');
$check('posts per page', $source['messages_per_page'], 25);

$pdo->exec('DROP TABLE xf_user_ban, xf_option');
$check('works without the ban table', count($users()), 3);
$source = $manifest->invoke(new XFFM\Blob\Builder($db, $state), '/tmp')['source'];
$check('works without the options table', [$source['board_url'], $source['messages_per_page']], ['', 20]);

// ------------------------------------------------------------ command line
$cli = static function (string $args) use ($root): array {
    exec("cd $root && php _exporter/$args 2>&1", $lines, $exit);
    return [$exit, implode("\n", $lines)];
};
$has = static fn (array $r, int $exit, string $text): bool => $r[0] === $exit && strpos($r[1], $text) !== false;
$sets = static fn (): array => glob(XFFM_EXPORT_DIR . '/xf_export_*') ?: [];
$check('typo starts nothing', [$has($cli('run.php strat'), 2, 'Unknown command'), $has($cli('build.php strat'), 2, 'Unknown command')], [true, true]);
$check('help', $has($cli('run.php --help'), 0, 'continue where it stopped'), true);
@mkdir(XFFM_EXPORT_DIR . '/current', 0750, true);
file_put_contents(XFFM_EXPORT_DIR . '/current/users.jsonl', "{}\n");
$check('no package from an unfinished export', [$has($cli('build.php'), 1, 'not finished'), $sets()], [true, []]);
$check('status says it is not finished', $has($cli('run.php status'), 0, 'export is not finished'), true);
foreach ((new XFFM\Export\Manager($db, $state, XFFM\Config::load()))->status() as $t) {
    $state->updateTask($t['task'], 'done', 0, 1, 1);
}
$check('status says the package is missing', $has($cli('run.php status'), 0, 'package is still missing'), true);
$out = $cli('run.php');
$check('export continues into the package', [$has($out, 0, 'Your package is ready'), count($sets())], [true, 1]);
$check('shows the folder and files', strpos($out[1], $sets()[0]) !== false && strpos($out[1], 'vol_000_meta.tar') !== false, true);
$manifest = json_decode((string) file_get_contents($sets()[0] . '/export_manifest.json'), true);
$check('checksums and no leftovers', [$manifest['volumes'][0]['sha256'], count(glob($sets()[0] . '/*'))], [hash_file('sha256', $sets()[0] . '/vol_000_meta.tar'), 2]);
$check('progress bar', preg_match('~ 1/1 package file .*100%~', $out[1]), 1);
$check('says what to do next', strpos($out[1], 'php _importer/run.php all') !== false, true);
$check('running again does not make another', [$has($cli('run.php'), 0, 'Your package is ready'), count($sets())], [true, 1]);
$check('reset asks first', [$has($cli('run.php reset'), 1, '--yes'), count($sets())], [true, 1]);
$check('reset --yes deletes', [$cli('run.php reset --yes')[0], $sets()], [0, []]);

// ------------------------------------------------------------ login
// A stand-in for XenForo: the cookie names the logged in user. The real session
// check is XenForo's own and is not tested here.
file_put_contents("$root/src/XF.php", '<?php class FakeApp { function start() {} } class XF {
    static function start($dir) { echo "noise"; ob_start(); }
    static function setupApp($class) { if (($_COOKIE["fake"] ?? "") === "crash") throw new Exception("x"); return new FakeApp; }
    static function visitor() { return (object) ["user_id" => (int) ($_COOKIE["fake"] ?? 0)]; }
}');
$pdo->exec('CREATE TABLE xf_admin (user_id INT PRIMARY KEY, is_super_admin TINYINT); INSERT INTO xf_admin VALUES (1, 1), (2, 0)');
$server = proc_open(['php', '-S', '127.0.0.1:8099', '-t', $root], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
usleep(700000);
$request = static function (string $path, string $cookie = '', ?array $post = null): array {
    $ch = curl_init("http://127.0.0.1:8099/_exporter/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIE => $cookie]
        + ($post === null ? [] : [CURLOPT_POSTFIELDS => http_build_query($post)]));
    $body = (string) curl_exec($ch);
    preg_match('/^Location: (.*?)\r$/mi', $body, $to);
    preg_match('/^Set-Cookie: (xffm_auth=[^;]+)(.*?)\r$/mi', $body, $set);
    return ['status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'to' => $to[1] ?? '', 'cookie' => $set[1] ?? '', 'flags' => $set[2] ?? '', 'body' => $body];
};
$token = (new XFFM\Security())->token();
$status = static fn (string $path, string $cookie = '') => $request($path, $cookie)['status'];

@unlink(XFFM_STATE_DIR . '/.access_token');
$request('login.php');
$check('login page creates the token file it points to', is_file(XFFM_STATE_DIR . '/.access_token'), true);
$token = (new XFFM\Security())->token();
$check('console sends strangers to the login page', $request('console.php')['to'], 'login.php?to=console.php');
$check('data endpoints refuse strangers', array_map($status, ['run.php?action=reset', 'build.php', 'download.php', 'validate.php']), [403, 403, 403, 403]);
$check('login page does not reveal the token', strpos($request('login.php')['body'], $token), false);
$check('stranger, regular admin, crash: not let in', [$request('login.php')['cookie'], $request('login.php', 'fake=2')['cookie'],
    $request('login.php', 'fake=3')['cookie'], $request('login.php', 'fake=crash')['cookie']], ['', '', '', '']);
$says = static fn (string $path, string $cookie, string $text) => strpos($request($path, $cookie)['body'], $text) !== false;
$check('says that the forum login is not enough', $says('login.php?retry=1', '', 'not logged in to the admin panel yet'), true);
$check('no error on the first visit', $says('login.php', '', 'role="alert"'), false);
$check('says when the admin is not a super admin', $says('login.php', 'fake=2', 'not as a super administrator'), true);
$login = $request('login.php', 'fake=1');
$check('super admin goes straight to the console', [$login['status'], $login['to'], $login['cookie'] !== ''], [302, 'console.php', true]);
$check('cookie flags', [stripos($login['flags'], 'HttpOnly') !== false, stripos($login['flags'], 'SameSite=Strict') !== false, stripos($login['flags'], 'path=/_exporter/') !== false], [true, true, true]);
$check('console opens', $status('console.php', $login['cookie']), 200);
// The same browser a minute later: the login has to be confirmed by XenForo again
$sign = static fn (string $v) => 'xffm_auth=' . $v . '.' . hash_hmac('sha256', $v, $token);
$later = $sign('xenforo.' . (time() - 60) . '.' . (time() - 30));
$check('console asks XenForo again', $request('console.php', $later)['to'], 'login.php?to=console.php');
$check('start page asks XenForo again', $request('index.php', $later)['to'], 'login.php?to=index.php');
$check('and returns to the start page', $request('login.php?to=index.php', "$later; fake=1")['to'], 'index.php');
$check('no redirect to other sites', $request('login.php?to=https://example.com', "$later; fake=1")['to'], 'console.php');
$check('still logged in to XenForo: let in', $request('login.php', "$later; fake=1")['to'], 'console.php');
$out = $request('login.php', $later);
$check('logged out of XenForo: refused and forgotten', [$out['status'], stripos($out['body'], 'xffm_auth=deleted') !== false], [403, true]);
$check('a running export is not interrupted', $status('run.php?action=status', $later), 200);
$check('login expires after an hour without use', $status('run.php?action=status', $sign('token.' . (time() - 9000) . '.' . (time() - 3700))), 403);
$check('token login stays without XenForo', $status('console.php', $sign('token.' . (time() - 600) . '.' . (time() - 30))), 200);
$check('web: no package from an unfinished export', strpos($request('build.php?action=slice', $login['cookie'])['body'], '"ok":false') !== false, true);
$check('data endpoint opens', $status('run.php?action=status', $login['cookie']), 200);
$check('invented cookie is refused', $status('run.php?action=status', 'xffm_auth=abc'), 403);
$check('wrong token is refused', [$request('login.php', '', ['access_token' => 'x'])['status'], $request('login.php', '', ['access_token' => ''])['cookie']], [403, '']);
$check('right token is accepted', $request('login.php', '', ['access_token' => " $token\n"])['to'], 'console.php');
$old = $request("console.php?token=$token");
$check('?token= still works and leaves the address bar', [$old['to'], $old['cookie'] !== ''], ['console.php', true]);
$check('?token= still works for scripts', $status("run.php?action=status&token=$token"), 200);
proc_terminate($server);

$pdo->exec('DROP DATABASE xenforo_test');
exec('rm -rf /tmp/xf-test');
echo $failed ? "\n$failed FAILED\n" : "\nAll passed.\n";
exit($failed ? 1 : 0);
