<?php
declare(strict_types=1);

return static function (PDO $server, string $dsn, string $user, string $pass): void {
    $name = 'brvtal_test_waitlist_rotation_' . bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE ' . $name);
    try {
        $db = new PDO($dsn . ';dbname=' . $name, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        migrations_it_assert($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'isolated waitlist rotation fixture');
        $directory = __DIR__ . '/../../../database/';
        $migration = 'migration_zz_ticketing_waitlist_rotation_01.sql';
        $path = $directory . $migration;
        $sql = (string)file_get_contents($path);
        $db->exec('CREATE TABLE events (id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('CREATE TABLE event_ticket_types (id INT UNSIGNED PRIMARY KEY, event_id INT UNSIGNED NOT NULL,
            UNIQUE KEY uq_type_event (id,event_id), FOREIGN KEY (event_id) REFERENCES events(id)) ENGINE=InnoDB');
        $db->exec('CREATE TABLE ticket_buyers (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('INSERT INTO events VALUES (1),(2)');
        $db->exec('INSERT INTO event_ticket_types VALUES (1,1),(2,1),(3,2)');
        $db->exec('INSERT INTO ticket_buyers VALUES (1),(2),(3)');
        $db->exec((string)file_get_contents($directory . 'migration_ticketing_waitlist_01.sql'));
        $insert = $db->prepare("INSERT INTO ticket_waitlist_entries
            (id,event_id,ticket_type_id,buyer_id,consent_version,consent_at_utc,unsubscribe_hash,created_at_utc,updated_at_utc)
            VALUES (?,?,?,?,'fixture-v1',?,?,?,?)");
        $first = '2026-01-01 00:00:00.000001';
        $same = '2026-01-01 00:00:00.000002';
        foreach ([[1,1,1,1,$first],[2,1,1,2,$same],[3,1,1,3,$same],[4,1,2,1,$first],[5,2,3,1,$first]] as $row) {
            [$id,$event,$type,$buyer,$created] = $row;
            $insert->execute([$id,$event,$type,$buyer,$created,hash('sha256', 'synthetic-' . $id),$created,$created]);
        }
        $legacy = static fn(): array => $db->query('SELECT * FROM ticket_waitlist_entries ORDER BY id')->fetchAll();
        $before = $legacy();
        $proof = static fn(): array => brvtalMigrationSchemaProof($db, $migration);
        $disposition = static fn(): string => brvtalMigrationProofDisposition($migration, $proof());
        $plan = static fn(): array => brvtalMigrationBuildReconciliationPlan([
            'registry_exists' => true, 'orphaned_records' => [],
            'migrations' => [
                ['migration' => 'migration_schema_migrations_01.sql', 'state' => 'applied'],
                ['migration' => $migration, 'state' => 'pending'],
            ],
        ], [$migration => $proof()], [$migration => true]);
        migrations_it_assert($disposition() === 'apply' && $plan()['apply'] === [$migration], 'new schema eligible for apply');
        brvtalMigrationAssertReconciliationSql($migration, $sql, $proof());
        $parts = explode('CREATE TABLE IF NOT EXISTS ticket_waitlist_offer_attempts', $sql, 2);
        migrations_it_assert(count($parts) === 2, 'partial fixture identifies tables');
        $db->exec($parts[0]);
        migrations_it_assert($disposition() === 'blocked' && $plan()['blocked'] === [$migration], 'partial schema blocks reconcile');
        $db->exec('DROP TABLE ticket_waitlist_return_priorities'); // Only the empty synthetic table.
        $registry = brvtal_migration_apply_file($db, $directory . 'migration_schema_migrations_01.sql', 'ci');
        migrations_it_assert($registry['status'] === 'applied', 'fixture migration registry');
        $receipt = brvtal_migration_apply_file($db, $path, 'ci');
        migrations_it_assert($receipt['status'] === 'applied'
            && hash_equals(hash_file('sha256', $path), $receipt['checksum_sha256']), 'exact SQL blob applied');
        migrations_it_assert($disposition() === 'baseline' && $plan()['baseline'] === [$migration], 'full schema baselines');
        $priorityRows = static fn(): array => $db->query('SELECT * FROM ticket_waitlist_return_priorities ORDER BY entry_id')->fetchAll();
        $history = static fn(): array => $db->query('SELECT * FROM ticket_waitlist_offer_attempts ORDER BY id')->fetchAll();
        migrations_it_assert($legacy() === $before && $priorityRows() === [] && $history() === [], 'no historic mutation or backfill');
        $order = static function (int $event, int $type) use ($db): array {
            $stmt = $db->prepare("SELECT e.id FROM ticket_waitlist_entries e
                LEFT JOIN ticket_waitlist_return_priorities p ON p.entry_id=e.id
                WHERE e.event_id=? AND e.ticket_type_id=? AND e.status='waiting'
                ORDER BY COALESCE(p.priority_at_utc,e.created_at_utc),e.id");
            $stmt->execute([$event,$type]);
            return array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
        };
        migrations_it_assert($order(1,1) === [1,2,3] && $order(1,2) === [4] && $order(2,3) === [5], 'original FIFO incl. tie and isolation');
        $rotate = $db->prepare('INSERT INTO ticket_waitlist_return_priorities VALUES (?,?)
            ON DUPLICATE KEY UPDATE priority_at_utc=VALUES(priority_at_utc)');
        // Simulate only the future writer under the Event mutex. A strictly later
        // priority also resolves clock ties; id alone cannot put the oldest last.
        $tail = $db->prepare("SELECT DATE_ADD(MAX(COALESCE(p.priority_at_utc,e.created_at_utc)), INTERVAL 1 MICROSECOND)
            FROM ticket_waitlist_entries e LEFT JOIN ticket_waitlist_return_priorities p ON p.entry_id=e.id
            WHERE e.event_id=? AND e.ticket_type_id=? AND e.status='waiting'");
        $db->beginTransaction();
        $db->query('SELECT id FROM events WHERE id=1 FOR UPDATE')->fetchColumn();
        $tail->execute([1,1]);
        $rotate->execute([1,$tail->fetchColumn()]);
        migrations_it_assert($order(1,1) === [2,3,1], 'expired first returns to tail despite timestamp ties');
        $tail->execute([1,1]);
        $rotate->execute([2,$tail->fetchColumn()]);
        migrations_it_assert($order(1,1) === [3,1,2], 'second return does not monopolize queue');
        $tail->execute([1,1]);
        $rotate->execute([1,$tail->fetchColumn()]);
        $db->commit();
        migrations_it_assert($order(1,1) === [3,2,1] && count($priorityRows()) === 2
            && $order(1,2) === [4] && $order(2,3) === [5] && $legacy() === $before, 'repeat return preserves original age and other queues');
        $reject = static function (callable $operation, array $codes, string $reason): void {
            try {
                $operation();
            } catch (PDOException $error) {
                migrations_it_assert(in_array((int)($error->errorInfo[1] ?? 0), $codes, true), $reason);
                return;
            }
            throw new RuntimeException($reason . ': unexpectedly accepted');
        };
        $reject(static fn() => $rotate->execute([99,$first]), [1452], 'orphan return rejected');
        $attempt = $db->prepare('INSERT INTO ticket_waitlist_offer_attempts
            (entry_id,attempt_no,offered_at_utc,expires_at_utc,status,resolved_at_utc,delivery_status,delivery_recorded_at_utc)
            VALUES (?,?,?,?,?,?,?,?)');
        $start = '2026-01-01 00:10:00.000000';
        $expiry = '2026-01-01 00:20:00.000000';
        $later = '2026-01-01 00:30:00.000000';
        $a = [1,1,$start,$expiry,'expired',$expiry,'accepted',$start];
        $attempt->execute($a);
        $attempt->execute([1,2,$expiry,$later,'offered',null,'pending',null]);
        $attempt->execute([2,1,$start,$expiry,'unsubscribed',$start,'suppressed',$start]);
        $attempt->execute([3,1,$start,$expiry,'offered',null,'failed',$start]);
        $attempt->execute([4,1,$start,$expiry,'offered',null,'unknown',$start]);
        $reject(static fn() => $attempt->execute($a), [1062], 'duplicate attempt identity');
        $reject(static fn() => $attempt->execute([99,1,$start,$expiry,'offered',null,'pending',null]), [1452], 'orphan attempt');
        $reject(static fn() => $attempt->execute([1,0,$start,$expiry,'offered',null,'pending',null]), [4025,3819], 'positive attempt number');
        $reject(static fn() => $attempt->execute([1,3,$start,$start,'offered',null,'pending',null]), [4025,3819], 'invalid window');
        $reject(static fn() => $attempt->execute([1,3,$start,$expiry,'expired',$start,'pending',null]), [4025,3819], 'premature expiry');
        $reject(static fn() => $attempt->execute([1,3,$start,$expiry,'redeemed',$expiry,'pending',null]), [4025,3819], 'expired offer cannot be redeemed');
        $reject(static fn() => $attempt->execute([1,3,$start,$expiry,'offered',$start,'pending',null]), [4025,3819], 'open attempt not resolved');
        $reject(static fn() => $attempt->execute([1,3,$start,$expiry,'offered',null,'failed',null]), [4025,3819], 'delivery outcome requires timestamp');
        $reject(static fn() => $attempt->execute([1,3,$start,$expiry,'offered',null,'pending',$start]), [4025,3819], 'pending has no outcome timestamp');
        $reject(static fn() => $db->exec('DELETE FROM ticket_waitlist_entries WHERE id=1'), [1451], 'history restricts orphaning');
        $rows = $history();
        $priorities = $priorityRows();
        migrations_it_assert(count($rows) === 5 && $rows[0]['status'] === 'expired'
            && $rows[0]['delivery_status'] === 'accepted' && $rows[1]['status'] === 'offered'
            && $rows[1]['delivery_status'] === 'pending' && $rows[0]['id'] !== $rows[1]['id'], 'separate attempt and delivery states');
        migrations_it_assert(array_keys($rows[0]) === ['id','entry_id','attempt_no','offered_at_utc','expires_at_utc',
            'status','resolved_at_utc','delivery_status','delivery_recorded_at_utc'], 'history stores no extra payload or secret');
        $repeat = brvtal_migration_apply_file($db, $path, 'ci');
        $db->exec($sql); // Raw DDL replay is also inert.
        migrations_it_assert($repeat['status'] === 'already_applied' && $disposition() === 'baseline'
            && $history() === $rows && $priorityRows() === $priorities && $legacy() === $before, 'reapply preserves all data');
        $db->exec('ALTER TABLE ticket_waitlist_offer_attempts DROP INDEX uq_waitlist_attempt_sequence,
            ADD KEY idx_waitlist_attempt_entry (entry_id)');
        migrations_it_assert($disposition() === 'blocked' && $plan()['blocked'] === [$migration], 'missing dedup constraint blocks proof');
    } finally {
        $server->exec('DROP DATABASE ' . $name);
    }
    echo "BRVTAL waitlist rotation migration MariaDB integration passed.\n";
};
