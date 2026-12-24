<?php
/**
 * Security — access protection for the migrator's web interface.
 *
 * On a LIVE server _exporter/ is web-accessible. Without protection, anyone from
 * the internet could start an export and download the database dump. Therefore:
 *  - On first run a random token is generated and stored in state/.access_token.
 *  - Every web request must supply the correct token (?token=... or X-XFFM-Token header).
 *  - CLI mode is exempt (local access).
 *
 * The token file is additionally protected by an .htaccess rule (deny from all on state/).
 */

declare(strict_types=1);

namespace XFFM;

final class Security
{
    private const COOKIE = 'xffm_auth';
    private const IDLE_SECONDS = 3600;

    private string $tokenFile;

    public function __construct(?string $tokenFile = null)
    {
        $this->tokenFile = $tokenFile ?? (XFFM_STATE_DIR . '/.access_token');
    }

    /**
     * Return the existing token or generate it on the first call.
     */
    public function token(): string
    {
        if (is_file($this->tokenFile)) {
            $tok = trim((string) file_get_contents($this->tokenFile));
            if ($tok !== '') {
                return $tok;
            }
        }
        $tok = bin2hex(random_bytes(24));
        file_put_contents($this->tokenFile, $tok, LOCK_EX);
        @chmod($this->tokenFile, 0600);
        return $tok;
    }

    /**
     * Check the request. CLI always passes. Web must have the correct token.
     */
    public function check(): bool
    {
        if (XFFM_IS_CLI) {
            return true;
        }
        $expected = $this->token();
        $provided = $_GET['token']
            ?? $_POST['token']
            ?? ($_SERVER['HTTP_X_XFFM_TOKEN'] ?? '');
        $provided = is_string($provided) ? $provided : '';

        return ($provided !== '' && hash_equals($expected, $provided)) || $this->hasCookie();
    }

    public function tokenFile(): string
    {
        return $this->tokenFile;
    }

    /**
     * Remember this browser. $via: 'xenforo' or 'token'.
     *
     * The cookie is "via.verified.seen.signature". `verified` is when the login was
     * checked, `seen` the last request; it expires after an hour without requests.
     * The signature uses the token, so a new token ends all logins.
     */
    public function logIn(string $via): void
    {
        $this->sendCookie($via, time());
    }

    public function logOut(): void
    {
        if (isset($_COOKIE[self::COOKIE])) {
            setcookie(self::COOKIE, '', ['expires' => 1] + $this->cookieOptions());
        }
    }

    /** @return array{via:string,verified:int,seen:int}|null */
    public function currentLogin(): ?array
    {
        $parts = explode('.', is_string($_COOKIE[self::COOKIE] ?? null) ? $_COOKIE[self::COOKIE] : '');
        if (count($parts) !== 4 || !hash_equals($this->sign("$parts[0].$parts[1].$parts[2]"), $parts[3])) {
            return null;
        }
        $login = ['via' => $parts[0], 'verified' => (int) $parts[1], 'seen' => (int) $parts[2]];
        return time() - $login['seen'] < self::IDLE_SECONDS ? $login : null;
    }

    private function hasCookie(): bool
    {
        $login = $this->currentLogin();
        if ($login !== null && time() - $login['seen'] >= 60) {
            $this->sendCookie($login['via'], $login['verified']); // still in use
        }
        return $login !== null;
    }

    private function sendCookie(string $via, int $verified): void
    {
        $value = "$via.$verified." . time();
        setcookie(self::COOKIE, $value . '.' . $this->sign($value), $this->cookieOptions());
    }

    /** @return array<string,mixed> */
    private function cookieOptions(): array
    {
        return [
            'path' => rtrim(str_replace('\\', '/', dirname((string) $_SERVER['SCRIPT_NAME'])), '/') . '/',
            'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
            'httponly' => true,
            // Strict: other sites must not be able to trigger actions such as reset
            'samesite' => 'Strict',
        ];
    }

    private function sign(string $value): string
    {
        return hash_hmac('sha256', $value, $this->token());
    }

    /**
     * For pages opened in the browser. Someone who came in through XenForo is sent
     * past login.php every time, so logging out of XenForo also closes the exporter.
     */
    public function enforcePage(): void
    {
        if (XFFM_IS_CLI) {
            return;
        }
        header('Cache-Control: no-store');
        $login = $this->currentLogin();
        $fresh = $login !== null && ($login['via'] === 'token' || time() - $login['verified'] <= 10);
        if (!$fresh && !($this->check() && isset($_GET['token']))) {
            header('Location: login.php?to=' . basename((string) $_SERVER['SCRIPT_NAME']), true, 302);
            exit;
        }
        if (isset($_GET['token'])) {
            // Keep the token out of the address bar, history and server logs
            $this->logIn('token');
            header('Location: ' . basename((string) $_SERVER['SCRIPT_NAME']), true, 302);
            exit;
        }
    }

    /**
     * Halt execution if access is not authorized.
     */
    public function enforce(): void
    {
        if ($this->check()) {
            return;
        }
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "403 — Access denied.\n\n";
        echo "Open login.php in this folder to log in.\n";
        exit;
    }
}
