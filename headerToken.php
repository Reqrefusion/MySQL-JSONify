<?php

/**
 * Optional HMAC header token for trusted machine-to-machine callers.
 *
 * The token is HMAC-SHA256 over "<public>:" keyed with the server secret, then
 * Base62-encoded for a compact, URL/header-safe value. Verification uses a
 * constant-time comparison to avoid timing attacks.
 *
 * SECURITY: MD5 (used by the original implementation) has been replaced with
 * SHA-256, and strcasecmp() with hash_equals().
 */
require_once(__DIR__ . '/Base62.php');

class HeaderToken
{
    private const ALGO = 'sha256';

    public function verifyToken(string $public, string $providedToken, string $secretKey): bool
    {
        if ($public === '' || $providedToken === '' || $secretKey === '') {
            return false;
        }
        $expected = $this->mkToken($public, $secretKey);
        return hash_equals($expected, $providedToken);
    }

    public function mkToken(string $public, string $secretKey): string
    {
        $hmac = hash_hmac(self::ALGO, $public . ':', $secretKey);
        return Base62::encode($hmac);
    }
}
