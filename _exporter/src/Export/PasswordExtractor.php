<?php
/**
 * PasswordExtractor — extracts the password hash from xf_user_authenticate.
 *
 * XenForo keeps auth data as a PHP-serialized object in the `data` column,
 * and the algorithm type in `scheme_class`. On this installation we have:
 *
 *   XF:Core12   -> bcrypt ($2y$10$...), 60 characters -> directly portable to Flarum
 *   XF:vBulletin-> legacy vBulletin: md5(md5(pw).salt), hash(32)+salt -> needs fallback
 *   XF:NoPassword-> no password (social/not set)                     -> reset/social
 *
 * Lossless: we export the exact scheme_class and everything needed (hash, salt) so
 * the importer can choose a strategy without guessing.
 */

declare(strict_types=1);

namespace XFFM\Export;

final class PasswordExtractor
{
    /**
     * @param string|null $schemeClass value of xf_user_authenticate.scheme_class
     * @param string|null $data        serialized blob xf_user_authenticate.data
     * @return array{hash_type:string,password_hash:?string,salt:?string,scheme_class:?string,needs_rehash:bool}
     */
    public function extract(?string $schemeClass, ?string $data): array
    {
        $result = [
            'hash_type' => 'none',
            'password_hash' => null,
            'salt' => null,
            'scheme_class' => $schemeClass,
            'needs_rehash' => true, // true = Flarum cannot directly use the hash
        ];

        if ($data === null || $data === '') {
            // No data -> NoPassword or empty.
            $result['hash_type'] = $this->isNoPassword($schemeClass) ? 'none' : 'none';
            return $result;
        }

        $decoded = @unserialize($data, ['allowed_classes' => false]);
        if (!is_array($decoded)) {
            return $result;
        }

        // bcrypt (XF2 Core)
        if ($this->looksLikeBcrypt($decoded['hash'] ?? null)) {
            $result['hash_type'] = 'bcrypt';
            $result['password_hash'] = (string) $decoded['hash'];
            $result['needs_rehash'] = false; // Flarum uses PHP password_verify -> works immediately
            return $result;
        }

        // vBulletin legacy: hash + salt
        if (isset($decoded['hash'], $decoded['salt'])) {
            $result['hash_type'] = 'vbulletin';
            $result['password_hash'] = (string) $decoded['hash'];
            $result['salt'] = (string) $decoded['salt'];
            $result['needs_rehash'] = true; // needs a custom handler or reset
            return $result;
        }

        // Unknown but has a hash
        if (isset($decoded['hash'])) {
            $result['hash_type'] = 'unknown';
            $result['password_hash'] = (string) $decoded['hash'];
            $result['needs_rehash'] = true;
        }

        return $result;
    }

    private function looksLikeBcrypt($hash): bool
    {
        if (!is_string($hash) || strlen($hash) !== 60) {
            return false;
        }
        return strncmp($hash, '$2y$', 4) === 0
            || strncmp($hash, '$2a$', 4) === 0
            || strncmp($hash, '$2b$', 4) === 0;
    }

    private function isNoPassword(?string $schemeClass): bool
    {
        return $schemeClass !== null && stripos($schemeClass, 'NoPassword') !== false;
    }
}
