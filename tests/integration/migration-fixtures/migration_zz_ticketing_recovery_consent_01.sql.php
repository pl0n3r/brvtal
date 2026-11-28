<?php
declare(strict_types=1);

return static function (PDO $server, string $dsn, string $user, string $pass): void {
    $name = 'brvtal_test_recovery_grants_' . bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE ' . $name);
    try {
        $db = new PDO($dsn . ';dbname=' . $name, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $directory = __DIR__ . '/../../../database/';
        $migration = 'migration_zz_ticketing_recovery_consent_01.sql';
        $sql = (string)file_get_contents($directory . $migration);
        $db->exec('CREATE TABLE events (id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('CREATE TABLE ticket_buyers (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('INSERT INTO events VALUES (1),(2)');
        $db->exec('INSERT INTO ticket_buyers VALUES (1),(2)');
        $legacy = explode('CREATE TABLE IF NOT EXISTS ticket_recovery_previews',
            (string)file_get_contents($directory . 'migration_ticketing_recovery_01.sql'), 2);
        migrations_it_assert(count($legacy) === 2, 'legacy projection migration shape');
        $db->exec($legacy[0]);
        $db->exec("INSERT INTO ticket_recovery_consents VALUES
            (1,1,'marketing-legacy','2026-01-01',NULL,'2026-02-01')");
        $legacySnapshot = static fn(): array => $db->query('SELECT * FROM ticket_recovery_consents')->fetchAll();
        $before = $legacySnapshot();
        $proof = static fn(): array => brvtalMigrationSchemaProof($db, $migration);
        migrations_it_assert(brvtalMigrationProofDisposition($migration, $proof()) === 'apply', 'grant schema absent');
        brvtalMigrationAssertReconciliationSql($migration, $sql, $proof());
        $db->exec($sql);
        migrations_it_assert($proof()['complete'], 'grant schema proof complete');
        $snapshot = static fn(): array => $db->query('SELECT * FROM ticket_recovery_consent_grants ORDER BY id')->fetchAll();
        migrations_it_assert($snapshot() === [] && $legacySnapshot() === $before, 'no legacy backfill or mutation');
        $insert = $db->prepare("INSERT INTO ticket_recovery_consent_grants
            (buyer_id,event_id,policy_version,origin,consented_at_utc,expires_at_utc,revoked_at_utc,active_slot)
            VALUES (?,?,'marketing-fixture-v1',?,?,?,?,?)");
        $values = [1,1,'checkout','2026-01-02','2026-02-02',null,1];
        $insert->execute($values);
        $reject = static function (callable $operation, string $message): void {
            try {
                $operation();
            } catch (PDOException $error) {
                migrations_it_assert($error->getCode() === '23000', $message);
                return;
            }
            throw new RuntimeException($message);
        };
        $reject(static fn() => $insert->execute($values), 'only one current generation per buyer/event');
        $reject(static fn() => $insert->execute([1,2,'checkout','2026-01-02','2026-02-02',null,2]), 'invalid slot');
        $reject(static fn() => $insert->execute([1,2,'checkout','2026-01-02','2026-02-02','2026-01-03',1]), 'revoked cannot remain current');
        $reject(static fn() => $insert->execute([1,2,'checkout','2026-02-02','2026-01-02',null,1]), 'invalid expiry');
        $reject(static fn() => $insert->execute([9,2,'checkout','2026-01-02','2026-02-02',null,1]), 'foreign buyer rejected');
        $insert->execute([1,2,'account','2026-01-02','2026-02-02',null,1]);
        $insert->execute([2,1,'account','2026-01-02','2026-02-02',null,1]);
        $db->exec("UPDATE ticket_recovery_consent_grants SET active_slot=NULL,revoked_at_utc='2026-01-03'
            WHERE buyer_id=1 AND event_id=1 AND active_slot=1");
        $insert->execute([1,1,'account','2026-01-04','2026-02-04',null,1]);
        $rows = $snapshot();
        migrations_it_assert(count($rows) === 4 && $rows[0]['revoked_at_utc'] !== null
            && $rows[0]['origin'] === 'checkout' && $rows[3]['origin'] === 'account'
            && $rows[0]['active_slot'] === null && (int)$rows[3]['active_slot'] === 1
            && $rows[1]['revoked_at_utc'] === null && $rows[2]['revoked_at_utc'] === null,
            'regrant preserves original withdrawal, origin and isolated other consents');
        // Retirement on expiry is not a claim that the buyer withdrew.
        $db->exec("UPDATE ticket_recovery_consent_grants SET active_slot=NULL WHERE buyer_id=1 AND event_id=2 AND active_slot=1");
        $insert->execute([1,2,'checkout','2026-02-03','2026-03-03',null,1]);
        $rows = $snapshot();
        migrations_it_assert(count($rows) === 5 && $rows[1]['revoked_at_utc'] === null
            && $rows[1]['active_slot'] === null, 'expired generation retained without false withdrawal');
        $db->exec($sql);
        migrations_it_assert(brvtalMigrationProofDisposition($migration, $proof()) === 'baseline'
            && $snapshot() === $rows && $legacySnapshot() === $before, 'repeat is data-safe');
        $db->exec('ALTER TABLE ticket_recovery_consent_grants DROP INDEX uq_recovery_grant_current,
            ADD KEY idx_recovery_grant_buyer (buyer_id)');
        migrations_it_assert(!$proof()['complete'], 'missing uniqueness fails structural proof');
    } finally {
        $server->exec('DROP DATABASE ' . $name);
    }
    echo "BRVTAL recovery consent grant migration MariaDB integration passed.\n";
};
