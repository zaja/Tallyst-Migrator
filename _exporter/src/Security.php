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

        return $provided !== '' && hash_equals($expected, $provided);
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
        echo "The migrator requires an access token.\n";
        echo "The token is located in: " . $this->tokenFile . "\n";
        echo "Add it as ?token=... in the URL.\n";
        exit;
    }
}
