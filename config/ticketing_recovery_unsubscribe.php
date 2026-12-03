<?php
declare(strict_types=1);

require_once __DIR__ . '/ticketing_recovery_consent.php';

/** Synthetic-only bearer capability. No HTTP consumer, persistence or production key lookup. */
final class BrvtalRecoveryUnsubscribeFixture
{
    private const string DOMAIN = 'brvtal-recovery-unsubscribe-v1';
    private const string PREFIX = 'ru1.';
    private const string CIPHER = 'aes-256-gcm';
    // 3 unsigned 64-bit identifiers + 26-byte UTC DATETIME(6).
    private const int PAYLOAD_BYTES = 50;
    // 12-byte nonce + 16-byte tag + 50-byte ciphertext = 78 bytes / 104 base64url chars.
    private const int TOKEN_BYTES = 108;

    private static function key(?string $material): ?string
    {
        if ($material === null || strlen($material) !== 32 || $material === str_repeat("\0", 32)
            || PHP_INT_SIZE !== 8 || !function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')
            || !in_array(self::CIPHER, openssl_get_cipher_methods(), true)) {
            return null;
        }
        return hash_hkdf('sha256', $material, 32, self::DOMAIN);
    }

    private static function utc(string $value): bool
    {
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}$/D', $value)) {
            return false;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d H:i:s.u') === $value;
    }

    private static function encode(string $bytes): string
    {
        return strtr(base64_encode($bytes), '+/', '-_');
    }

    /** Only the current affirmative grant can issue a capability; no caller-supplied generation or expiry. */
    public static function issue(PDO $db, int $buyer, int $event, ?string $material): ?string
    {
        $key = self::key($material);
        if ($key === null || $buyer < 1 || $event < 1 || !BrvtalRecoveryConsentFixture::allowed($db)) {
            return null;
        }
        $grant = BrvtalRecoveryConsentFixture::read($db, $buyer, $event);
        if ($grant === null) {
            return null;
        }
        $generation = (int)$grant['id'];
        $expiry = (string)$grant['expires_at_utc'];
        // The existing revoke fence uses signed PHP ints. Never issue the
        // saturated value, which could alias a larger unsigned DB generation.
        if ($generation < 1 || $generation === PHP_INT_MAX || (string)$generation !== (string)$grant['id']
            || !self::utc($expiry)) {
            return null;
        }
        $plain = pack('J3', $buyer, $event, $generation) . $expiry;
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag, self::DOMAIN, 16);
        if (!is_string($cipher) || strlen($cipher) !== self::PAYLOAD_BYTES || strlen($tag) !== 16) {
            return null;
        }
        return self::PREFIX . self::encode($nonce . $tag . $cipher);
    }

    /** Private authentication only: identifiers never leave this helper, and expiry uses the fixture DB's UTC clock. */
    private static function decode(PDO $db, string $token, ?string $material): ?array
    {
        $key = self::key($material);
        if ($key === null || strlen($token) !== self::TOKEN_BYTES
            || !preg_match('/^ru1\.[A-Za-z0-9_-]{104}$/D', $token)
            || !BrvtalRecoveryConsentFixture::allowed($db)) {
            return null;
        }
        $encoded = substr($token, strlen(self::PREFIX));
        $sealed = base64_decode(strtr($encoded, '-_', '+/'), true);
        if (!is_string($sealed) || strlen($sealed) !== 78 || self::encode($sealed) !== $encoded) {
            return null;
        }
        $plain = openssl_decrypt(
            substr($sealed, 28),
            self::CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            substr($sealed, 0, 12),
            substr($sealed, 12, 16),
            self::DOMAIN
        );
        if (!is_string($plain) || strlen($plain) !== self::PAYLOAD_BYTES) {
            return null;
        }
        $ids = unpack('Jbuyer/Jevent/Jgeneration', substr($plain, 0, 24));
        $expiry = substr($plain, 24);
        if (!$ids || min($ids) < 1 || $ids['generation'] === PHP_INT_MAX || !self::utc($expiry)) {
            return null;
        }
        $now = (string)$db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        if (!self::utc($now) || $expiry <= $now) {
            return null;
        }
        return $ids + ['expiry' => $expiry];
    }

    /** Non-mutating check of the current active evidence, not an authentication/session grant. */
    public static function validate(PDO $db, string $token, ?string $material): bool
    {
        $claims = self::decode($db, $token, $material);
        if ($claims === null) {
            return false;
        }
        $grant = BrvtalRecoveryConsentFixture::read($db, $claims['buyer'], $claims['event']);
        return $grant !== null && (string)$grant['id'] === (string)$claims['generation']
            && $grant['expires_at_utc'] === $claims['expiry'];
    }

    /** The existing locked generation fence handles replay and prevents stale withdrawal of a newer grant. */
    public static function revoke(PDO $db, string $token, ?string $material): bool
    {
        $claims = self::decode($db, $token, $material);
        return $claims !== null && BrvtalRecoveryConsentFixture::revoke(
            $db,
            $claims['buyer'],
            $claims['event'],
            $claims['generation']
        );
    }
}
