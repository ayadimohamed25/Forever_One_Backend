<?php
namespace App\Services;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class JwtService {
    /// An access token lives one hour.
    public const TTL = 3600;

    /// A token can be exchanged for a new one up to 8 hours after it was
    /// issued, even once expired: the app renews it while in use, so the
    /// session only ends after 8 hours without activity.
    public const REFRESH_WINDOW = 8 * 3600;

    public static function generate(array $claims): string {
        $now = time();
        $payload = array_merge($claims, [
            'iat' => $now,
            'exp' => $now + self::TTL,
            'rfx' => $now + self::REFRESH_WINDOW,
        ]);
        return JWT::encode($payload, $_ENV['JWT_SECRET'], 'HS256');
    }

    public static function verify(string $token): array {
        return (array) JWT::decode($token, new Key($_ENV['JWT_SECRET'], 'HS256'));
    }

    /// The claims of a token presented for renewal. The signature is always
    /// checked; an expired token is accepted only inside its refresh window.
    /// Throws on a forged token or a window that has passed.
    public static function verifyForRefresh(string $token): array {
        try {
            $claims = self::verify($token);
        } catch (ExpiredException $e) {
            // Thrown only after the signature was verified.
            $claims = (array) $e->getPayload();
        }
        $until = (int) ($claims['rfx'] ?? (((int) ($claims['iat'] ?? 0)) + self::REFRESH_WINDOW));
        if ($until < time()) {
            throw new \UnexpectedValueException('REFRESH_WINDOW_PASSED');
        }
        return $claims;
    }
}
