<?php
/**
 * login.php — opens the console for a XenForo super administrator.
 *
 * Whoever is logged in to the XenForo admin panel as a super administrator gets
 * in directly. This is checked again whenever a page is opened, so logging out
 * of XenForo closes the exporter too. The access token remains as a fallback.
 * A regular administrator is not enough: the export contains password hashes
 * and private messages.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use XFFM\Config;
use XFFM\Database;
use XFFM\Security;

if (XFFM_IS_CLI) {
    fwrite(STDERR, "login.php is for the browser.\n");
    exit(1);
}

$security = new Security();
$failed = false;
$problem = '';
$login = $security->currentLogin();
$via = 'token';
$ok = $login !== null && $login['via'] === 'token';

if (!$ok && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $given = $_POST['access_token'] ?? '';
    $ok = is_string($given) && hash_equals($security->token(), trim($given));
    $failed = !$ok;
} elseif (!$ok) {
    $adminId = xenforoAdminId();
    $ok = isSuperAdmin($adminId);
    $via = 'xenforo';
    if ($adminId > 0) {
        $problem = 'You are logged in to the admin panel, but not as a super administrator. Log in with a super administrator account.';
    } elseif (isset($_GET['retry'])) {
        $problem = 'You are not logged in to the admin panel yet. Being logged in to the forum is not enough: '
            . 'open the admin panel, enter your password there, then come back.';
    }
}

header('Cache-Control: no-store');
if ($ok) {
    $security->logIn($via);
    header('Location: ' . (($_GET['to'] ?? '') === 'index.php' ? 'index.php' : 'console.php'), true, 302);
    exit;
}

/**
 * User id logged in to the XenForo admin panel, 0 if none. XenForo itself checks
 * the session; this page is the only place in the exporter that loads XenForo.
 */
function xenforoAdminId(): int
{
    $level = ob_get_level();
    ob_start();
    try {
        if (!is_file(XFFM_XF_ROOT . '/src/XF.php')) {
            return 0;
        }
        require_once XFFM_XF_ROOT . '/src/XF.php';
        \XF::start(XFFM_XF_ROOT);
        \XF::setupApp('XF\Admin\App')->start();
        return (int) \XF::visitor()->user_id;
    } catch (\Throwable $e) {
        error_log('[XFFM] XenForo login check failed: ' . $e->getMessage());
        return 0;
    } finally {
        while (ob_get_level() > $level) {
            ob_end_clean();
        }
    }
}

function isSuperAdmin(int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    try {
        $db = new Database(Config::load());
        $table = $db->quoteIdent($db->table('admin'));
        return (int) $db->fetchValue("SELECT is_super_admin FROM $table WHERE user_id = ?", [$userId]) === 1;
    } catch (\Throwable $e) {
        error_log('[XFFM] Super admin check failed: ' . $e->getMessage());
        return false;
    }
}

$security->logOut();
$security->token(); // creates the file this page points to
$e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
http_response_code(403);
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Tallyst Exporter: log in</title>
<style>
  :root{color-scheme:dark}
  *{box-sizing:border-box}
  body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#080a0e;color:#e9eef4;font:16px/1.55 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
  main{width:100%;max-width:480px;background:#11161d;border:1px solid #232c38;border-radius:14px;padding:28px}
  h1{margin:0 0 8px;font-size:22px}
  p{margin:0 0 18px;color:#b4bfcc}
  strong{color:#e9eef4}
  .btn{display:block;width:100%;padding:12px;border:0;border-radius:9px;background:#2ea043;color:#fff;font:600 16px/1.3 inherit;font-family:inherit;text-align:center;text-decoration:none;cursor:pointer}
  .btn.alt{background:#1b232e;border:1px solid #334050}
  .btn+.btn{margin-top:10px}
  details{margin-top:22px;border-top:1px solid #232c38;padding-top:16px}
  summary{cursor:pointer}
  details p{margin:12px 0}
  code{overflow-wrap:anywhere;color:#e9eef4}
  label{display:block;margin-bottom:6px}
  input{width:100%;padding:11px;margin-bottom:12px;border:1px solid #334050;border-radius:9px;background:#080a0e;color:inherit;font:inherit}
  p.err{padding:12px 14px;border:1px solid #8e1519;border-radius:9px;background:#2a1013;color:#ffb3ad}
  :focus-visible{outline:2px solid #6cb6ff;outline-offset:2px}
</style>
</head>
<body>
<main>
  <h1>Log in to the exporter</h1>
  <?php if ($problem !== ''): ?><p class="err" role="alert"><?= $e($problem) ?></p><?php endif; ?>
  <p>You need to be logged in to the XenForo <strong>admin panel</strong> (<code>admin.php</code>) as a super administrator. <strong>Being logged in to the forum is not enough</strong>: the admin panel has its own login.</p>
  <a class="btn" href="../admin.php" target="_blank" rel="noopener">1. Log in to the admin panel</a>
  <a class="btn alt" href="login.php?retry=1">2. Continue to the exporter</a>
  <details<?= $failed ? ' open' : '' ?>>
    <summary>Use an access token instead</summary>
    <p>The token is in this file on the server, outside the forum folder. The file is hidden, because its name starts with a dot:<br><code><?= $e($security->tokenFile()) ?></code></p>
    <form method="post" action="login.php">
      <?php if ($failed): ?><p class="err" role="alert">That token is not correct.</p><?php endif; ?>
      <label for="t">Access token</label>
      <input id="t" name="access_token" type="password" autocomplete="off" required>
      <button class="btn alt">Log in with the token</button>
    </form>
  </details>
</main>
</body>
</html>
