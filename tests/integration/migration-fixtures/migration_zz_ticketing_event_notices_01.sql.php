<?php
declare(strict_types=1);

return static function (PDO $server, string $dsn, string $user, string $pass): void {
    $database = 'brvtal_test_notices_' . bin2hex(random_bytes(6));
    $server->exec('CREATE DATABASE ' . $database . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $db = $other = null;
    try {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
        $db = new PDO($dsn . ';dbname=' . $database, $user, $pass, $options);
        $other = new PDO($dsn . ';dbname=' . $database, $user, $pass, $options);
        migrations_it_assert($db->query('SELECT DATABASE()')->fetchColumn() === $database, 'isolated notice fixture');
        $directory = __DIR__ . '/../../../database';
        $name = 'migration_zz_ticketing_event_notices_01.sql';
        $parents = ['migration_mail_templates_01.sql','migration_ticketing_mail_outbox_01.sql',
            'migration_ticketing_orders_01.sql','migration_ticketing_refund_events_01.sql'];
        $actions = array_map(static fn(string $n): array => ['migration'=>$n,'action'=>'apply'],
            array_keys(brvtal_migrations_discover($directory)));
        $order = array_column(brvtalMigrationOrderDependencyActions($actions), 'migration');
        foreach ($parents as $parent) {
            migrations_it_assert(array_search($parent,$order,true) < array_search($name,$order,true),
                'notice migration follows parent ' . $parent);
        }
        $db->exec('CREATE TABLE events (id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('CREATE TABLE admins (id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('CREATE TABLE event_ticket_types (id INT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED NOT NULL) ENGINE=InnoDB');
        foreach ($parents as $parent) {
            $db->exec((string)file_get_contents($directory . '/' . $parent));
        }
        $db->exec('INSERT INTO events VALUES (1),(2),(3)');
        $db->exec('INSERT INTO admins VALUES (1),(2)');
        $db->exec("INSERT INTO ticket_buyers (id,public_id) VALUES
            (1,UNHEX(REPEAT('01',16))),(2,UNHEX(REPEAT('02',16))),(3,UNHEX(REPEAT('03',16)))");
        $db->exec("INSERT INTO ticket_orders (id,public_id,buyer_id,event_id,checkout_key_hash,status,total_cop) VALUES
            (1,UNHEX(REPEAT('11',16)),1,1,REPEAT('a',64),'paid',100),
            (2,UNHEX(REPEAT('12',16)),2,2,REPEAT('b',64),'paid',100),
            (3,UNHEX(REPEAT('13',16)),1,1,REPEAT('c',64),'paid',100),
            (4,UNHEX(REPEAT('14',16)),3,1,REPEAT('d',64),'paid',100)");
        $db->exec("INSERT INTO ticket_refund_event_decisions VALUES
            (1,'cancelled',1,'2026-01-02'),(2,'postponed',1,'2026-01-02')");
        $db->exec("INSERT INTO mail_template_registry (id,scope,template_key,published_version_id) VALUES
            (1,'ticketing','event_cancelled',1),(2,'ticketing','event_postponed',2),
            (3,'ticketing','order_cancelled',3),(4,'forms','event_cancelled',6)");
        $db->exec("INSERT INTO mail_template_versions
            (id,template_id,version_number,kind,document_json,author_admin_id,first_published_at) VALUES
            (1,1,1,'draft','{}',1,'2026-01-01'),(2,2,1,'draft','{}',1,'2026-01-01'),
            (3,3,1,'draft','{}',1,'2026-01-01'),(4,1,2,'draft','{}',1,NULL),
            (5,1,3,'draft','{}',1,'2026-01-05'),(6,4,1,'draft','{}',1,'2026-01-01')");
        $snapshot = static fn(): array => array_map(
            static fn(string $table): array => $db->query('SELECT * FROM ' . $table . ' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC),
            ['events','admins','ticket_buyers','ticket_orders','ticket_refund_event_decisions','mail_template_versions']);
        $before = $snapshot();
        $sql = (string)file_get_contents($directory . '/' . $name);
        $proof = static fn(): array => brvtalMigrationSchemaProof($db,$name);
        $disposition = static fn(): string => brvtalMigrationProofDisposition($name,$proof());
        migrations_it_assert($disposition()==='apply','notice proof absent');
        brvtalMigrationAssertReconciliationSql($name,$sql,$proof());
        $db->exec('ALTER TABLE ticket_refund_event_decisions ADD UNIQUE KEY uq_notice_decision (event_id,cause,declared_at_utc)');
        migrations_it_assert($disposition()==='blocked','partial notice proof fails closed');
        $db->exec($sql);
        migrations_it_assert($disposition()==='baseline','notice proof complete');
        $reject = static function (callable $operation, array $codes, string $reason): void {
            try {
                $operation();
            } catch (PDOException $error) {
                migrations_it_assert(in_array((int)($error->errorInfo[1] ?? 0),$codes,true),$reason);
                return;
            }
            migrations_it_assert(false,$reason . ': unexpectedly accepted');
        };
        $check = [4025,3819];
        $notice = $db->prepare('INSERT INTO ticket_event_notices VALUES (?,?,?,?)');
        $notice->execute([1,1,'cancelled','2026-01-02']);
        $notice->execute([2,2,'postponed','2026-01-02']);
        $reject(static fn()=>$notice->execute([3,1,'postponed','2026-01-02']),[1452],'wrong cause');
        $reject(static fn()=>$notice->execute([3,3,'cancelled','2026-01-02']),[1452],'missing authoritative decision');
        $reject(static fn()=>$notice->execute([3,1,'cancelled','2026-01-03']),[1452,1062],'wrong decision time');
        $reject(static fn()=>$notice->execute([3,1,'cancelled','2026-01-02']),[1062],'one series per incident');
        $key = random_bytes(32);
        $audience = hash_hmac('sha256','brvtal:event-notice-audience:v1:fixture:1:1:1,3',$key,true);
        $digest = hash_hmac('sha256','brvtal:event-notice-recipient:v1:fixture:1:1:1:one',$key,true);
        $digest2 = hash_hmac('sha256','brvtal:event-notice-recipient:v1:fixture:1:1:2:one',$key,true);
        $revision = $db->prepare('INSERT INTO ticket_event_notice_revisions
            (notice_id,revision,event_id,cause,created_by_admin_id,created_at_utc,template_key,template_id,
             template_version_id,template_first_published_at_utc,audience_hmac,audience_hmac_version,audience_count,policy_version)
            VALUES (?,?,?,?,1,?,?,?,?,?,?,1,?,?)');
        $draft = [1,1,1,'cancelled','2026-01-03','event_cancelled',null,null,null,$audience,2,null];
        $revision->execute($draft);
        $revision->execute([2,1,2,'postponed','2026-01-03','event_postponed',2,2,'2026-01-01',$audience,1,null]);
        $reject(static fn()=>$revision->execute($draft),[1062],'duplicate revision');
        $reject(static fn()=>$revision->execute(array_replace($draft,[1=>0])),$check,'positive revision');
        $reject(static fn()=>$revision->execute(array_replace($draft,[1=>3,2=>2])),[1452],'cross-event revision');
        $reject(static fn()=>$revision->execute(array_replace($draft,[1=>3,5=>'order_cancelled'])),$check,'wrong notice template key');
        $reject(static fn()=>$revision->execute(array_replace($draft,[1=>3,6=>2,7=>2,8=>'2026-01-01'])),[1452],'wrong registry key');
        $reject(static fn()=>$revision->execute(array_replace($draft,[1=>3,6=>4,7=>6,8=>'2026-01-01'])),[1452],'wrong registry scope');
        $reject(static fn()=>$revision->execute(array_replace($draft,[1=>3,6=>1,7=>2,8=>'2026-01-01'])),[1452],'cross-template version');
        $reject(static fn()=>$revision->execute(array_replace($draft,[1=>3,6=>1,7=>4,8=>'2026-01-01'])),[1452],'unpublished version');
        $reject(static fn()=>$revision->execute(array_replace($draft,[1=>3,6=>1])),$check,'partial template snapshot');
        $insert = 'INSERT INTO ticket_event_notice_recipients
            (notice_id,revision,event_id,buyer_id,witness_order_id,recipient_hmac) VALUES (?,?,?,?,?,?)';
        $recipient = $db->prepare($insert);
        $competing = $other->prepare($insert);
        $first = [1,1,1,1,1,$digest];
        $reject(static fn()=>$recipient->execute($first),[1452],'draft cannot create recipient intent');
        $reject(static fn()=>$db->exec("UPDATE ticket_event_notice_revisions SET confirmed=1,
            confirmed_by_admin_id=2,confirmed_at_utc='2026-01-04' WHERE notice_id=1 AND revision=1"),
            $check,'confirmation requires policy and published version');
        $confirm = $db->prepare("UPDATE ticket_event_notice_revisions SET template_id=?,template_version_id=?,
            template_first_published_at_utc='2026-01-01',policy_version='fixture-policy',confirmed=1,
            confirmed_by_admin_id=2,confirmed_at_utc='2026-01-04' WHERE notice_id=? AND revision=?");
        $confirm->execute([1,1,1,1]);
        $confirm->execute([2,2,2,1]);
        $reject(static fn()=>$recipient->execute([1,1,2,2,2,$digest]),[1452],'cross-event recipient');
        $reject(static fn()=>$recipient->execute([1,1,1,2,2,$digest]),[1452],'wrong event order');
        $reject(static fn()=>$recipient->execute([1,1,1,3,1,$digest]),[1452],'wrong buyer order');
        $other->exec('SET SESSION innodb_lock_wait_timeout=1');
        $db->beginTransaction();
        $recipient->execute($first);
        $reject(static fn()=>$competing->execute([1,1,1,1,3,$digest]),[1205],'competing buyer waits on unique key');
        $db->commit();
        $reject(static fn()=>$competing->execute([1,1,1,1,3,$digest]),[1062],'duplicate buyer across orders');
        $reject(static fn()=>$recipient->execute([1,1,1,3,4,$digest]),[1062],'duplicate mailbox HMAC');
        $recipient->execute([2,1,2,2,2,$digest]);
        migrations_it_assert((int)$db->query('SELECT COUNT(*) FROM ticket_mail_outbox')->fetchColumn()===0,
            'draft, confirmation and recipient intent do not create mail');
        $reject(static fn()=>$db->exec("UPDATE ticket_event_notice_recipients SET intent_state='enqueued' WHERE notice_id=1"),
            $check,'enqueue requires outbox');
        $reject(static fn()=>$db->exec("UPDATE ticket_event_notice_recipients SET intent_state='enqueued',outbox_id=99 WHERE notice_id=1"),
            [1452],'outbox must exist');
        // Synthetic existing outbox reference only; no sender or provider.
        $db->exec("INSERT INTO ticket_mail_outbox (id,message_key,payload_hash,related_ref,recipient_email,subject,body_text)
            VALUES (1,'fixture-notice',REPEAT('e',64),'fixture-event','fixture@example.invalid','Fixture','Fixture')");
        $db->exec("UPDATE ticket_event_notice_recipients SET intent_state='enqueued',outbox_id=1 WHERE notice_id=1");
        $reject(static fn()=>$db->exec("UPDATE ticket_event_notice_recipients SET intent_state='enqueued',outbox_id=1 WHERE notice_id=2"),
            [1062],'one outbox belongs to one intent');
        $revision->execute(array_replace($draft,[1=>2,9=>hash_hmac('sha256','brvtal:event-notice-audience:v1:fixture:1:2:1',$key,true),10=>1]));
        $reject(static fn()=>$recipient->execute([1,2,1,1,1,$digest2]),[1452],'new revision requires independent confirmation');
        $confirm->execute([1,1,1,2]);
        $recipient->execute([1,2,1,1,1,$digest2]);
        $db->exec('UPDATE mail_template_registry SET published_version_id=5 WHERE id=1');
        $db->exec("UPDATE ticket_event_notice_revisions SET cancelled_by_admin_id=2,cancelled_at_utc='2026-01-06'
            WHERE notice_id=1 AND revision=1");
        $reject(static fn()=>$db->exec('DELETE FROM ticket_event_notice_revisions WHERE notice_id=1 AND revision=1'),
            [1451],'recipient history restricts deletion');
        $db->exec($sql);
        migrations_it_assert($disposition()==='baseline' && $snapshot()===$before,'repeat DDL preserves parent data');
        migrations_it_assert((int)$db->query("SELECT COUNT(*) FROM ticket_event_notice_revisions
            WHERE notice_id=1 AND template_version_id=1 AND confirmed=1")->fetchColumn()===2,'published pointer changes do not replace pinned versions');
        migrations_it_assert((int)$db->query("SELECT COUNT(*) FROM ticket_event_notice_recipients
            WHERE notice_id=1 AND ((revision=1 AND outbox_id=1 AND intent_state='enqueued')
            OR (revision=2 AND outbox_id IS NULL AND intent_state='pending'))")->fetchColumn()===2,
            'cancellation and new revision preserve prior outbox without replay');
        migrations_it_assert((int)$db->query('SELECT COUNT(*) FROM ticket_mail_outbox')->fetchColumn()===1,'no automatic outbox');
        $columns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('ticket_event_notices','ticket_event_notice_revisions','ticket_event_notice_recipients')")
            ->fetchAll(PDO::FETCH_COLUMN);
        migrations_it_assert(!array_filter($columns,static fn(string $c): bool=>preg_match('/email|address|body|qr|token|secret/i',$c)===1),
            'no copied recipient address, message, credential or QR');
    } finally {
        if ($db instanceof PDO && $db->inTransaction()) $db->rollBack();
        $other = $db = null;
        $server->exec('DROP DATABASE ' . $database);
    }
    echo "BRVTAL event notice ledger MariaDB integration passed.\n";
};
