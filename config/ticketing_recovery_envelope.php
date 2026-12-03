<?php
declare(strict_types=1);

require_once __DIR__ . '/ticketing_recovery.php';

/** Internal fixture primitive; callers must retain their order/dispatch transaction. */
final class BrvtalRecoveryMailEnvelope
{
    private const string PREFIX = 'BRVTAL_RECOVERY_SEALED_V1:';
    private const string DOMAIN = 'brvtal-recovery-mail-envelope-v1';
    private const string CIPHER = 'aes-256-gcm';
    private const int MAX_BODY = 12000;
    private const int OVERHEAD = 44; // pair identifier (16), nonce (12), tag (16)

    /** The key is explicit synthetic material, never read from deployment configuration. */
    private static function key(PDO $db, ?string $material): ?string
    {
        if ($material === null || strlen($material) !== 32 || $material === str_repeat("\0", 32)
            || !$db->inTransaction() || !brvtalRecoverySynthetic($db)
            || !function_exists('openssl_encrypt') || !function_exists('openssl_decrypt')
            || !in_array(self::CIPHER, openssl_get_cipher_methods(), true)) {
            return null;
        }
        return hash_hkdf('sha256', $material, 32, self::DOMAIN);
    }

    private static function orderId(array $job): ?int
    {
        $message = $job['message_key'] ?? null;
        $recipient = $job['recipient_email'] ?? null;
        $subject = $job['subject'] ?? null;
        if (!is_string($message) || !preg_match('/^order:([1-9]\d{0,18}):abandoned_checkout$/D', $message, $match)
            || (string)(int)$match[1] !== $match[1] || ($job['related_ref'] ?? null) !== 'order:' . $match[1]
            || ($job['template_key'] ?? null) !== 'reminder'
            || !array_key_exists('template_version', $job) || $job['template_version'] !== null
            || !is_string($recipient) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)
            || !is_string($subject) || $subject === '' || strlen($subject) > 255 || strpbrk($subject, "\r\n") !== false) {
            return null;
        }
        return (int)$match[1];
    }

    private static function context(PDO $db, array $job, ?string $material): ?array
    {
        $key = self::key($db, $material);
        $orderId = self::orderId($job);
        if ($key === null || $orderId === null) return null;
        // Re-read the live grant under the existing lock; the caller cannot supply
        // a generation or reuse a stale snapshot to open a historical job.
        $order = brvtalRecoveryLockedOrder($db, $orderId);
        if (!$order || $order['grant'] === null || $order['email'] !== $job['recipient_email']) {
            return null;
        }
        $grant = $order['grant'];
        $binding = json_encode([self::DOMAIN, $db->query('SELECT DATABASE()')->fetchColumn(),
            $job['message_key'], $job['related_ref'], $job['recipient_email'], $job['subject'],
            $job['template_key'], $job['template_version'],
            (string)$order['buyer_id'], (string)$order['event_id'], (string)$grant['id'],
            $grant['policy_version'], $grant['origin'], $grant['consented_at_utc'], $grant['expires_at_utc']]);
        return $binding === false ? null : [$key, $binding];
    }

    private static function validBody(string $body, string $part): bool
    {
        return $body !== '' && strlen($body) <= self::MAX_BODY
            && ($part !== 'body_html' || str_starts_with($body, '<!doctype html>'));
    }

    private static function aad(string $binding, string $pair, string $part): string
    {
        return hash('sha256', $binding . "\0" . $pair . "\0" . $part, true);
    }

    /** Return only the two sealed bodies; never write a row or contact a provider. */
    public static function seal(PDO $db, array $job, ?string $material): ?array
    {
        $context = self::context($db, $job, $material);
        if ($context === null) return null;
        [$key, $binding] = $context;
        $pair = random_bytes(16);
        $sealed = [];
        foreach (['body_text', 'body_html'] as $part) {
            $body = $job[$part] ?? null;
            if (!is_string($body) || !self::validBody($body, $part)) return null;
            $nonce = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($body, self::CIPHER, $key, OPENSSL_RAW_DATA,
                $nonce, $tag, self::aad($binding, $pair, $part), 16);
            if (!is_string($cipher) || strlen($tag) !== 16) return null;
            $sealed[$part] = self::PREFIX . base64_encode($pair . $nonce . $tag . $cipher);
        }
        return $sealed;
    }

    private static function decode(mixed $stored): ?string
    {
        if (!is_string($stored) || !str_starts_with($stored, self::PREFIX)
            || strlen($stored) > strlen(self::PREFIX) + 4 * (int)ceil((self::MAX_BODY + self::OVERHEAD) / 3)) {
            return null;
        }
        $encoded = substr($stored, strlen(self::PREFIX));
        $raw = base64_decode($encoded, true);
        return is_string($raw) && strlen($raw) > self::OVERHEAD
            && strlen($raw) <= self::MAX_BODY + self::OVERHEAD && base64_encode($raw) === $encoded ? $raw : null;
    }

    /** Authenticate both parts and return them in memory only for the exact current grant. */
    public static function open(PDO $db, array $job, ?string $material): ?array
    {
        $context = self::context($db, $job, $material);
        if ($context === null) return null;
        [$key, $binding] = $context;
        $text = self::decode($job['body_text'] ?? null);
        $html = self::decode($job['body_html'] ?? null);
        if ($text === null || $html === null || !hash_equals(substr($text, 0, 16), substr($html, 0, 16))) {
            return null;
        }
        $pair = substr($text, 0, 16);
        $opened = [];
        foreach (['body_text'=>$text, 'body_html'=>$html] as $part=>$raw) {
            $body = openssl_decrypt(substr($raw, self::OVERHEAD), self::CIPHER, $key, OPENSSL_RAW_DATA,
                substr($raw, 16, 12), substr($raw, 28, 16), self::aad($binding, $pair, $part));
            if (!is_string($body) || !self::validBody($body, $part)) return null;
            $opened[$part] = $body;
        }
        return $opened;
    }
}
