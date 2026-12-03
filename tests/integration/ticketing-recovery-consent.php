<?php
declare(strict_types=1);
// @brvtal-ci database
require_once __DIR__ . '/../../config/ticketing_recovery_unsubscribe.php';

function recoveryConsentAssert(bool $ok, string $why): void
{
    if (!$ok) throw new RuntimeException('#2393 ' . $why);
}

function recoveryConsentReject(callable $action, string $reason): void
{
    try {
        $action();
    } catch (DomainException $error) {
        recoveryConsentAssert($error->getMessage() === $reason, 'wrong rejection');
        return;
    }
    throw new RuntimeException('#2393 expected rejection ' . $reason);
}

$base = (string)getenv('BRVTAL_TEST_DB_NAME');
recoveryConsentAssert(getenv('BRVTAL_INTEGRATION_TESTS') === '1'
    && getenv('BRVTAL_TEST_DB_HOST') === '127.0.0.1'
    && preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D', $base) === 1, 'disposable database required');
$name = $base . '_recovery_consent_' . bin2hex(random_bytes(4));
$dsn = 'mysql:host=127.0.0.1;port=' . (getenv('BRVTAL_TEST_DB_PORT') ?: '3306') . ';charset=utf8mb4';
$user = (string)(getenv('BRVTAL_TEST_DB_USER') ?: 'root');
$pass = (string)getenv('BRVTAL_TEST_DB_PASS');
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
$server = new PDO($dsn, $user, $pass, $options);
$server->exec('CREATE DATABASE ' . $name);
try {
    $db = new PDO($dsn . ';dbname=' . $name, $user, $pass, $options);
    $db->exec('CREATE TABLE events (id INT UNSIGNED PRIMARY KEY, status VARCHAR(32),
        event_date DATETIME, published_at DATETIME NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE ticket_buyers (id BIGINT UNSIGNED PRIMARY KEY, status VARCHAR(16),
        email_verified_at DATETIME(6) NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE ticket_orders (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    foreach (['migration_ticketing_recovery_01.sql', 'migration_zz_ticketing_recovery_consent_01.sql'] as $file) {
        $sql = preg_replace('/^\s*--[^\n]*$/m', '', (string)file_get_contents(__DIR__ . '/../../database/' . $file));
        foreach (array_filter(array_map(trim(...), explode(';', $sql))) as $statement) $db->exec($statement);
    }
    $db->exec("INSERT INTO events VALUES (1,'published',DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY),NULL),
        (2,'tickets_available',DATE_ADD(UTC_TIMESTAMP(),INTERVAL 40 DAY),NULL),
        (3,'cancelled',DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY),NULL),
        (4,'published','2020-01-01',NULL),
        (5,'published',DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 DAY)),
        (6,'sold_out',DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY),NULL)");
    $db->exec("INSERT INTO ticket_buyers VALUES (1,'active',UTC_TIMESTAMP(6)),(2,'active',UTC_TIMESTAMP(6)),
        (3,'active',NULL),(4,'blocked',UTC_TIMESTAMP(6))");
    $policy = BrvtalRecoveryConsentFixture::policy();
    $version = $policy['version'];
    $grant = static fn(int $buyer, int $event, mixed $yes = true, string $origin = 'checkout', ?int $after = null): ?int =>
        BrvtalRecoveryConsentFixture::grant($db, $buyer, $event, $yes, $version, $origin, $after);
    $ledger = static fn(): array => $db->query('SELECT * FROM ticket_recovery_consent_grants ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $projection = static fn(): array => $db->query('SELECT * FROM ticket_recovery_consents ORDER BY buyer_id,event_id')->fetchAll(PDO::FETCH_ASSOC);
    putenv('BRVTAL_RECOVERY_CONSENT_FIXTURE');
    recoveryConsentAssert($grant(1,1) === null && BrvtalRecoveryConsentFixture::read($db,1,1) === null
        && !BrvtalRecoveryConsentFixture::revoke($db,1,1,1), 'disabled by default');
    putenv('BRVTAL_RECOVERY_CONSENT_FIXTURE=1');
    recoveryConsentAssert(BrvtalRecoveryConsentFixture::allowed($db) && !BrvtalRecoveryConsentFixture::allowed($server),
        'strict disposable database identity');
    putenv('BRVTAL_INTEGRATION_TESTS=0');
    recoveryConsentAssert($grant(1,1) === null, 'second guard');
    putenv('BRVTAL_INTEGRATION_TESTS=1');
    foreach ([null,false,0,1,'true','1',[]] as $value) {
        recoveryConsentAssert($grant(1,1,$value) === null, 'strict affirmative');
    }
    recoveryConsentAssert(BrvtalRecoveryConsentFixture::grant($db,1,1,true,'wrong','checkout') === null
        && $grant(1,1,true,'unknown') === null && $grant(0,1) === null && $grant(9,1) === null
        && $grant(3,1) === null && $grant(4,1) === null && $grant(1,9) === null
        && $grant(1,3) === null && $grant(1,4) === null && $grant(1,5) === null && $grant(1,6) === null
        && $ledger() === [] && $projection() === [], 'invalid context, no writes');

    $db->beginTransaction();
    try {
        $grant(1,1);
        throw new RuntimeException('#2393 expected nested transaction rejection');
    } catch (LogicException $error) {
        recoveryConsentAssert($error->getMessage() === 'RECOVERY_CONSENT_TRANSACTION_REQUIRED'
            && $db->inTransaction(), 'caller transaction remains intact');
    } finally {
        $db->rollBack();
    }
    $competitor = new PDO($dsn . ';dbname=' . $name, $user, $pass, $options);
    $competitor->exec('SET SESSION innodb_lock_wait_timeout=1');
    $db->beginTransaction();
    $db->query('SELECT id FROM ticket_buyers WHERE id=1 FOR UPDATE');
    try {
        BrvtalRecoveryConsentFixture::grant($competitor,1,1,true,$version,'checkout');
        throw new RuntimeException('#2393 buyer lock was bypassed');
    } catch (PDOException $error) {
        recoveryConsentAssert((int)($error->errorInfo[1] ?? 0) === 1205
            && !$competitor->inTransaction(), 'competing write waits for buyer mutex');
    } finally {
        $db->rollBack();
    }
    recoveryConsentAssert($ledger() === [] && $projection() === [], 'lock failure leaves no partial grant');
    $first = $grant(1,1);
    $snapshot = BrvtalRecoveryConsentFixture::read($db,1,1);
    recoveryConsentAssert($first !== null && (int)$snapshot['id'] === $first
        && $snapshot['policy_version'] === $version && $snapshot['origin'] === 'checkout', 'exact evidence');
    recoveryConsentAssert($grant(1,1) === $first && BrvtalRecoveryConsentFixture::read($db,1,1) === $snapshot,
        'identical grant does not renew expiration');
    recoveryConsentReject(static fn() => $grant(1,1,true,'account'), 'RECOVERY_CONSENT_ACTIVE_CONFLICT');
    $otherEvent = $grant(1,2);
    $otherBuyer = $grant(2,1,true,'account');
    recoveryConsentAssert(count($ledger()) === 3 && $otherEvent !== $otherBuyer && count($projection()) === 3,
        'independent buyer and event scopes');
    recoveryConsentAssert(!BrvtalRecoveryConsentFixture::revoke($db,2,1,$first), 'wrong buyer');
    // #2424: a sealed capability is read-only until explicit withdrawal, and scoped to one generation.
    $material = random_bytes(32);
    $wrongMaterial = random_bytes(32);
    $issue = static fn(int $buyer, int $event, ?string ...$keys): ?string =>
        BrvtalRecoveryUnsubscribeFixture::issue($db, $buyer, $event, $keys === [] ? $material : $keys[0]);
    $valid = static fn(string $token, ?string ...$keys): bool =>
        BrvtalRecoveryUnsubscribeFixture::validate($db, $token, $keys === [] ? $material : $keys[0]);
    $withdraw = static fn(string $token, ?string ...$keys): bool =>
        BrvtalRecoveryUnsubscribeFixture::revoke($db, $token, $keys === [] ? $material : $keys[0]);
    $before = [$ledger(),$projection()];
    $firstToken = $issue(1,1);
    $eventToken = $issue(1,2);
    $buyerToken = $issue(2,1);
    recoveryConsentAssert(is_string($firstToken) && is_string($eventToken) && is_string($buyerToken)
        && preg_match('/^ru1\.[A-Za-z0-9_-]{104}$/D', $firstToken) === 1
        && $firstToken !== $issue(1,1) && $firstToken !== $eventToken && $firstToken !== $buyerToken
        && $valid($firstToken) && $valid($eventToken) && $valid($buyerToken)
        && [$ledger(),$projection()] === $before, 'opaque scoped capability, fresh nonce, validation read-only');
    foreach ([null,'',str_repeat('x',31),str_repeat('x',33),str_repeat("\0",32)] as $invalidKey) {
        recoveryConsentAssert($issue(1,1,$invalidKey) === null && !$valid($firstToken,$invalidKey)
            && !$withdraw($firstToken,$invalidKey), 'invalid key fails closed');
    }
    recoveryConsentAssert($issue(9,1) === null && $issue(1,9) === null && $issue(3,1) === null
        && $issue(1,3) === null && !$valid($firstToken,$wrongMaterial) && !$withdraw($firstToken,$wrongMaterial),
        'no capability for absent grant or invalid buyer/event/key');
    // Test a different authenticated purpose and a genuinely expired capability, not only malformed bytes.
    $sealFixture = static function (string $domain, string $expiry, int $generation, int $buyer = 1, int $event = 1) use ($material): string {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(pack('J3',$buyer,$event,$generation) . $expiry,'aes-256-gcm',
            hash_hkdf('sha256',$material,32,$domain),OPENSSL_RAW_DATA,$nonce,$tag,$domain,16);
        return 'ru1.' . strtr(base64_encode($nonce . $tag . $cipher),'+/','-_');
    };
    $wrongPurpose = $sealFixture('brvtal-ticket-entry-secret-v1',$snapshot['expires_at_utc'],$first);
    $expiredToken = $sealFixture('brvtal-recovery-unsubscribe-v1','2020-01-01 00:00:00.000000',$first);
    $mismatchedGeneration = $sealFixture('brvtal-recovery-unsubscribe-v1',$snapshot['expires_at_utc'],$otherEvent);
    $badDate = $sealFixture('brvtal-recovery-unsubscribe-v1',str_repeat("\0",26),$first);
    $badId = $sealFixture('brvtal-recovery-unsubscribe-v1',$snapshot['expires_at_utc'],0);
    $tampered = $firstToken;
    $tampered[40] = $tampered[40] === 'A' ? 'B' : 'A';
    foreach ([$tampered,substr($firstToken,0,-1),$firstToken . 'A','ru2.' . substr($firstToken,4),
              $wrongPurpose,$expiredToken,$mismatchedGeneration,$badDate,$badId,str_repeat('A',4096)] as $invalidToken) {
        recoveryConsentAssert(!$valid($invalidToken) && !$withdraw($invalidToken), 'invalid capability rejected');
    }
    putenv('BRVTAL_RECOVERY_CONSENT_FIXTURE=0');
    recoveryConsentAssert($issue(1,1) === null && !$valid($firstToken) && !$withdraw($firstToken), 'fixture guard off');
    putenv('BRVTAL_RECOVERY_CONSENT_FIXTURE=1');
    putenv('BRVTAL_INTEGRATION_TESTS=0');
    recoveryConsentAssert($issue(1,1) === null && !$valid($firstToken) && !$withdraw($firstToken), 'integration guard off');
    putenv('BRVTAL_INTEGRATION_TESTS=1');
    recoveryConsentAssert(BrvtalRecoveryUnsubscribeFixture::issue($server,1,1,$material) === null
        && !BrvtalRecoveryUnsubscribeFixture::validate($server,$firstToken,$material)
        && !BrvtalRecoveryUnsubscribeFixture::revoke($server,$firstToken,$material)
        && [$ledger(),$projection()] === $before, 'wrong database and negative cases leave evidence untouched');
    recoveryConsentAssert($withdraw($firstToken) && !$valid($firstToken) && $issue(1,1) === null
        && BrvtalRecoveryConsentFixture::read($db,1,1) === null,
        'withdrawal');
    $withdrawn = $ledger()[0];
    recoveryConsentAssert($withdrawn['revoked_at_utc'] !== null && $withdrawn['active_slot'] === null
        && $withdraw($firstToken) && $ledger()[0] === $withdrawn, 'revoke replay');
    recoveryConsentAssert($grant(1,1,false) === null && $grant(1,1) === null && $ledger()[0] === $withdrawn, 'no implicit reconsent');
    recoveryConsentAssert(BrvtalRecoveryConsentFixture::inactiveGeneration($db,1,1) === $first, 'withdrawn fence');
    $second = $grant(1,1,true,'account',$first);
    recoveryConsentAssert($second > $first && $ledger()[0] === $withdrawn
        && $grant(1,1,true,'account',$first) === $second && $grant(1,1,true,'account',$second) === null
        && !BrvtalRecoveryConsentFixture::revoke($db,1,1,$first)
        && (int)BrvtalRecoveryConsentFixture::read($db,1,1)['id'] === $second, 'new generation survives stale revoke');
    $before = [$ledger(),$projection()];
    recoveryConsentAssert(!$valid($firstToken) && !$withdraw($firstToken) && $valid($eventToken) && $valid($buyerToken)
        && [$ledger(),$projection()] === $before, 'stale token cannot revoke reconsent or other scope');
    $secondToken = $issue(1,1);
    recoveryConsentAssert(is_string($secondToken) && $valid($secondToken), 'new grant gets own capability');

    // Move both fixture copies into the past, then retire the slot without forging withdrawal.
    foreach (['ticket_recovery_consent_grants','ticket_recovery_consents'] as $table) {
        $db->exec("UPDATE $table SET consented_at_utc='2020-01-01',expires_at_utc='2020-01-31'
            WHERE buyer_id=1 AND event_id=2");
    }
    $before = [$ledger(),$projection()];
    recoveryConsentAssert(BrvtalRecoveryConsentFixture::read($db,1,2) === null && !$valid($eventToken)
        && $issue(1,2) === null && [$ledger(),$projection()] === $before, 'expired evidence never authorizes');
    recoveryConsentAssert($grant(1,2) === null && BrvtalRecoveryConsentFixture::inactiveGeneration($db,1,2) === $otherEvent,
        'expired replay cannot reconsent');
    $replacement = $grant(1,2,true,'checkout',$otherEvent);
    $before = [$ledger(),$projection()];
    recoveryConsentAssert(!$withdraw($eventToken) && !$valid($eventToken) && [$ledger(),$projection()] === $before,
        'expired token cannot revoke replacement');
    $expired = $ledger()[1];
    recoveryConsentAssert($replacement > $otherEvent && $expired['active_slot'] === null
        && $expired['revoked_at_utc'] === null && (int)BrvtalRecoveryConsentFixture::read($db,2,1)['id'] === $otherBuyer,
        'expiry is not revocation, other buyer unaffected');
    $db->exec("INSERT INTO ticket_recovery_consents VALUES
        (2,2,'marketing-legacy',UTC_TIMESTAMP(6),NULL,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 DAY))");
    $before = [$ledger(),$projection()];
    recoveryConsentReject(static fn() => BrvtalRecoveryConsentFixture::read($db,2,2), 'RECOVERY_CONSENT_DISCREPANCY');
    recoveryConsentReject(static fn() => $grant(2,2), 'RECOVERY_CONSENT_DISCREPANCY');
    recoveryConsentAssert([$ledger(),$projection()] === $before, 'legacy is not backfilled or overwritten');
    $db->exec("DELETE FROM ticket_recovery_consents WHERE buyer_id=2 AND event_id=2");
    $db->exec("UPDATE ticket_recovery_consents SET policy_version='mismatch' WHERE buyer_id=2 AND event_id=1");
    recoveryConsentReject(static fn() => BrvtalRecoveryConsentFixture::revoke($db,2,1,$otherBuyer), 'RECOVERY_CONSENT_DISCREPANCY');
    $db->exec("UPDATE ticket_recovery_consents SET policy_version='recovery-fixture-v1' WHERE buyer_id=2 AND event_id=1");

    foreach (['INSERT' => static fn() => $grant(2,2),
              'UPDATE' => static fn() => BrvtalRecoveryConsentFixture::revoke($db,1,1,$second)] as $operation => $action) {
        $before = [$ledger(),$projection()];
        $db->exec("CREATE TRIGGER reject_projection BEFORE $operation ON ticket_recovery_consents
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rejection'");
        try {
            $action();
            throw new RuntimeException('#2393 expected rollback');
        } catch (PDOException $error) {
            recoveryConsentAssert($error->getCode() === '45000', 'projection error');
        } finally {
            $db->exec('DROP TRIGGER reject_projection');
        }
        recoveryConsentAssert(!$db->inTransaction() && [$ledger(),$projection()] === $before, 'atomic rollback');
    }
    $before = [$ledger(),$projection()];
    $db->exec("CREATE TRIGGER corrupt_projection BEFORE INSERT ON ticket_recovery_consents
        FOR EACH ROW SET NEW.policy_version='mismatch'");
    try {
        recoveryConsentReject(static fn() => $grant(2,2), 'RECOVERY_CONSENT_DISCREPANCY');
        recoveryConsentAssert([$ledger(),$projection()] === $before, 'silent divergence rolls back');
    } finally {
        $db->exec('DROP TRIGGER corrupt_projection');
    }
    $db->exec("UPDATE events SET status='cancelled' WHERE id=1");
    recoveryConsentAssert($grant(1,1) === null && BrvtalRecoveryConsentFixture::read($db,1,1) === null
        && !$valid($secondToken) && $withdraw($secondToken) && $withdraw($secondToken), 'cancelled event still permits withdrawal');
    $db->exec("UPDATE ticket_buyers SET status='blocked' WHERE id=2");
    recoveryConsentAssert(BrvtalRecoveryConsentFixture::read($db,2,1) === null
        && !BrvtalRecoveryConsentFixture::revoke($db,2,1,$otherBuyer), 'buyer revalidation');

    // The signed PHP fence must never alias a future unsigned generation.
    $db->exec("INSERT INTO ticket_buyers VALUES (5,'active',UTC_TIMESTAMP(6))");
    $db->exec('ALTER TABLE ticket_recovery_consent_grants AUTO_INCREMENT=' . PHP_INT_MAX);
    recoveryConsentAssert($grant(5,2) === PHP_INT_MAX, 'signed boundary fixture');
    $before = [$ledger(),$projection()];
    recoveryConsentAssert($issue(5,2) === null, 'saturated generation cannot issue');
    $boundaryGrant = BrvtalRecoveryConsentFixture::read($db,5,2);
    $boundaryToken = $sealFixture('brvtal-recovery-unsubscribe-v1',$boundaryGrant['expires_at_utc'],PHP_INT_MAX,5,2);
    recoveryConsentAssert(!$valid($boundaryToken) && !$withdraw($boundaryToken)
        && [$ledger(),$projection()] === $before, 'saturated token rejected without mutation');
} finally {
    putenv('BRVTAL_RECOVERY_CONSENT_FIXTURE');
    $server->exec('DROP DATABASE ' . $name);
}
echo "BRVTAL_MARKED_DATABASE_PASS: ticketing-recovery-consent.php\n";
