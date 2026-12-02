<?php
declare(strict_types=1);

require_once __DIR__ . '/public_visibility.php';

final class BrvtalRecoveryConsentFixture
{
    /** #2393: synthetic policy only; deliberately not recognized by the legacy marketing producer. */
    public static function policy(): array
    {
        return [
            'version' => 'recovery-fixture-v1',
            'text' => 'Prueba sintética: acepto recordatorios de recuperación de este evento.',
            'ttl_days' => 30,
        ];
    }

    public static function allowed(PDO $db): bool
    {
        $base = (string)getenv('BRVTAL_TEST_DB_NAME');
        if (getenv('BRVTAL_RECOVERY_CONSENT_FIXTURE') !== '1'
            || getenv('BRVTAL_INTEGRATION_TESTS') !== '1'
            || getenv('BRVTAL_TEST_DB_HOST') !== '127.0.0.1'
            || !preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D', $base)
            || $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION
            || !str_starts_with((string)$db->getAttribute(PDO::ATTR_CONNECTION_STATUS), '127.0.0.1 ')) {
            return false;
        }
        $server = $db->query('SELECT DATABASE() AS db_name, VERSION() AS db_version')->fetch(PDO::FETCH_ASSOC);
        return $server && stripos((string)$server['db_version'], 'MariaDB') !== false
            && preg_match('/^' . preg_quote($base, '/') . '_recovery_consent_[0-9a-f]{8}$/D',
                (string)$server['db_name']) === 1;
    }
    private static function query(PDO $db, string $sql, array $args): PDOStatement
    {
        $query = $db->prepare($sql);
        $query->execute($args);
        return $query;
    }

    /** The latest generation and the legacy projection must describe the same evidence. */
    private static function snapshot(PDO $db, int $buyer, int $event, string $now): ?array
    {
        $args = [$buyer, $event];
        $grant = self::query($db, 'SELECT * FROM ticket_recovery_consent_grants
            WHERE buyer_id=? AND event_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE', $args)->fetch(PDO::FETCH_ASSOC);
        $projection = self::query($db, 'SELECT * FROM ticket_recovery_consents
            WHERE buyer_id=? AND event_id=? FOR UPDATE', $args)->fetch(PDO::FETCH_ASSOC);
        if (!$grant && !$projection) return null;
        if (!$grant || !$projection) throw new DomainException('RECOVERY_CONSENT_DISCREPANCY');
        foreach (['policy_version', 'consented_at_utc', 'expires_at_utc', 'revoked_at_utc'] as $field) {
            if ($grant[$field] !== $projection[$field]) throw new DomainException('RECOVERY_CONSENT_DISCREPANCY');
        }
        $active = self::query($db, 'SELECT id FROM ticket_recovery_consent_grants
            WHERE buyer_id=? AND event_id=? AND active_slot=1 FOR UPDATE', $args)->fetchColumn();
        $expected = $grant['active_slot'] === null ? false : (string)$grant['id'];
        if (($active === false ? false : (string)$active) !== $expected
            || $grant['consented_at_utc'] > $now
            || ($grant['revoked_at_utc'] !== null && $grant['revoked_at_utc'] > $now)
            || ($expected === false && $grant['revoked_at_utc'] === null && $grant['expires_at_utc'] > $now)) {
            throw new DomainException('RECOVERY_CONSENT_DISCREPANCY');
        }
        return $grant;
    }

    /** The caller supplies authenticated context in a future slice, never arbitrary HTTP fields. */
    private static function transaction(PDO $db, int $buyer, int $event, callable $operation): mixed
    {
        if ($buyer < 1 || $event < 1 || !self::allowed($db)) return null;
        if ($db->inTransaction()) throw new LogicException('RECOVERY_CONSENT_TRANSACTION_REQUIRED');
        $db->beginTransaction();
        try {
            // Serialize all generations and the legacy projection on the buyer first.
            $identity = self::query($db, "SELECT id FROM ticket_buyers
                WHERE id=? AND status='active' AND email_verified_at IS NOT NULL FOR UPDATE", [$buyer])->fetchColumn();
            $result = null;
            if ($identity !== false) {
                $eventRow = self::query($db, 'SELECT id,status,event_date,published_at FROM events
                    WHERE id=? FOR UPDATE', [$event])->fetch(PDO::FETCH_ASSOC);
                if ($eventRow) {
                    $now = (string)$db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
                    $current = self::snapshot($db, $buyer, $event, $now);
                    $result = $operation($current, $now, $eventRow);
                }
            }
            $db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($db->inTransaction()) $db->rollBack();
            throw $error;
        }
    }
    private static function eventEligible(array $event, string $now): bool
    {
        $zone = new DateTimeZone('America/Bogota');
        $clock = new DateTimeImmutable($now, new DateTimeZone('UTC'))->setTimezone($zone);
        if (strtolower(trim((string)($event['status'] ?? ''))) === 'sold_out' || empty($event['event_date'])) return false;
        // Editorial DATETIME values are Bogota wall-clock timestamps, not PHP's ambient timezone.
        foreach (['event_date', 'published_at'] as $field) {
            if ($event[$field] === null && $field === 'published_at') continue;
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$event[$field], $zone);
            if (!$date || $date->format('Y-m-d H:i:s') !== $event[$field]) return false;
            if ($field === 'event_date' && $date <= $clock) return false;
            $event[$field] = $date->format(DateTimeInterface::ATOM);
        }
        return brvtal_public_event_allows_ticketing($event, $clock);
    }
    private static function active(?array $grant, string $now): bool
    {
        return $grant !== null && $grant['active_slot'] !== null && $grant['revoked_at_utc'] === null
            && $grant['expires_at_utc'] > $now;
    }

    /** Expiry is not withdrawal; retire the slot without changing the historical evidence. */
    private static function retire(PDO $db, array $grant): void
    {
        self::query($db, 'UPDATE ticket_recovery_consent_grants SET active_slot=NULL
            WHERE id=? AND active_slot=1', [$grant['id']]);
    }

    public static function grant(
        PDO $db, int $buyer, int $event, mixed $affirmative, string $version, string $origin, ?int $afterGeneration = null
    ): ?int {
        $policy = self::policy();
        if ($affirmative !== true || $version !== $policy['version']
            || !in_array($origin, ['checkout', 'account'], true) || ($afterGeneration !== null && $afterGeneration < 1)) return null;
        return self::transaction($db, $buyer, $event,
            static function (?array $grant, string $now, array $eventRow) use ($db, $buyer, $event, $version, $origin, $policy, $afterGeneration): ?int {
                if (!self::eventEligible($eventRow, $now)) return null;
                if (self::active($grant, $now)) {
                    if ($grant['policy_version'] !== $version || $grant['origin'] !== $origin) {
                        throw new DomainException('RECOVERY_CONSENT_ACTIVE_CONFLICT');
                    }
                    // Only replay the action fenced to the predecessor, not a future withdrawal.
                    $prior = self::query($db, 'SELECT id FROM ticket_recovery_consent_grants
                        WHERE buyer_id=? AND event_id=? AND id<? ORDER BY id DESC LIMIT 1 FOR UPDATE',
                        [$buyer, $event, $grant['id']])->fetchColumn();
                    return ($prior === false ? null : (int)$prior) === $afterGeneration ? (int)$grant['id'] : null;
                }
                if (($grant === null ? null : (int)$grant['id']) !== $afterGeneration) return null;
                if ($grant !== null && $grant['active_slot'] !== null) self::retire($db, $grant);
                $expiry = new DateTimeImmutable($now, new DateTimeZone('UTC'))
                    ->modify('+' . $policy['ttl_days'] . ' days')->format('Y-m-d H:i:s.u');
                self::query($db, 'INSERT INTO ticket_recovery_consent_grants
                    (buyer_id,event_id,policy_version,origin,consented_at_utc,expires_at_utc)
                    VALUES (?,?,?,?,?,?)', [$buyer, $event, $version, $origin, $now, $expiry]);
                $id = (int)$db->lastInsertId();
                if ($id < 1) throw new RuntimeException('RECOVERY_CONSENT_INSERT_FAILED');
                if ($grant === null) {
                    self::query($db, 'INSERT INTO ticket_recovery_consents
                        (buyer_id,event_id,policy_version,consented_at_utc,expires_at_utc)
                        VALUES (?,?,?,?,?)', [$buyer, $event, $version, $now, $expiry]);
                } else {
                    self::query($db, 'UPDATE ticket_recovery_consents
                        SET policy_version=?,consented_at_utc=?,expires_at_utc=?,revoked_at_utc=NULL
                        WHERE buyer_id=? AND event_id=?', [$version, $now, $expiry, $buyer, $event]);
                }
                $written = self::snapshot($db, $buyer, $event, $now);
                if (!self::active($written, $now) || (int)$written['id'] !== $id
                    || $written['policy_version'] !== $version || $written['origin'] !== $origin
                    || $written['consented_at_utc'] !== $now || $written['expires_at_utc'] !== $expiry) {
                    throw new DomainException('RECOVERY_CONSENT_DISCREPANCY');
                }
                return $id;
            });
    }

    /** Fence for a NEW affirmative action; never itself evidence of authorization. */
    public static function inactiveGeneration(PDO $db, int $buyer, int $event): ?int
    {
        return self::transaction($db, $buyer, $event, static fn(?array $grant, string $now): ?int =>
            $grant !== null && !self::active($grant, $now) ? (int)$grant['id'] : null);
    }
    /** Exact active evidence only, never a legacy-only projection or expired generation. */
    public static function read(PDO $db, int $buyer, int $event): ?array
    {
        return self::transaction($db, $buyer, $event,
            static fn(?array $grant, string $now, array $eventRow): ?array =>
                self::active($grant, $now)
                && $grant['policy_version'] === self::policy()['version']
                && self::eventEligible($eventRow, $now) ? $grant : null);
    }

    /** Withdrawal remains possible for an event that is no longer eligible for new grants. */
    public static function revoke(PDO $db, int $buyer, int $event, int $expectedId): bool
    {
        if ($expectedId < 1) return false;
        return self::transaction($db, $buyer, $event,
            static function (?array $grant, string $now) use ($db, $buyer, $event, $expectedId): bool {
                if ($grant === null || (int)$grant['id'] !== $expectedId) return false;
                if ($grant['revoked_at_utc'] !== null) return true;
                if (!self::active($grant, $now)) {
                    if ($grant['active_slot'] !== null) self::retire($db, $grant);
                    return false;
                }
                self::query($db, 'UPDATE ticket_recovery_consent_grants
                    SET revoked_at_utc=?,active_slot=NULL WHERE id=?', [$now, $expectedId]);
                self::query($db, 'UPDATE ticket_recovery_consents SET revoked_at_utc=?
                    WHERE buyer_id=? AND event_id=?', [$now, $buyer, $event]);
                $written = self::snapshot($db, $buyer, $event, $now);
                if ($written === null || (int)$written['id'] !== $expectedId
                    || $written['revoked_at_utc'] !== $now || $written['active_slot'] !== null) {
                    throw new DomainException('RECOVERY_CONSENT_DISCREPANCY');
                }
                return true;
            }) === true;
    }
}
