<?php
declare(strict_types=1);
// Isolated MariaDB fixture: never contact the provider or store a real recipient.
require_once __DIR__ . '/../../config/ticketing_recovery.php';
require_once __DIR__ . '/../../config/ticketing_mail_templates.php';
function t29(bool $ok,string $why):void {if(!$ok)throw new RuntimeException('T29 '.$why);}
foreach ([['order_id'=>-1,'campaign'=>'checkout','idempotency_key'=>str_repeat('a',32)],
          ['order_id'=>1,'campaign'=>'email@buyer','idempotency_key'=>str_repeat('a',32)],
          ['order_id'=>1,'campaign'=>'checkout','idempotency_key'=>'short']] as $bad) {
    try {brvtalRecoveryInput($bad);throw new RuntimeException('invalid accepted');}
    catch (InvalidArgumentException) {}
}
$template=brvtalRecoveryTemplate('Rave test','prueba');
t29($template['marketing'] && !$template['sent'] && !$template['restore_hold'],
    'marketing never mistaken for transactional or automatically restores hold');
if (getenv('BRVTAL_INTEGRATION_TESTS')!=='1') {echo "T29 types OK; MariaDB skipped.\n";exit(0);}
$base=(string)getenv('BRVTAL_TEST_DB_NAME');
t29((bool)preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D',$base),'disposable namespace');
$name=$base.'_recovery_consent_'.bin2hex(random_bytes(4));
putenv('BRVTAL_RECOVERY_CONSENT_FIXTURE=1');
$dsn='mysql:host='.(getenv('BRVTAL_TEST_DB_HOST')?:'127.0.0.1')
    .';port='.(getenv('BRVTAL_TEST_DB_PORT')?:3306).';charset=utf8mb4';
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false];
$root=new PDO($dsn,(string)(getenv('BRVTAL_TEST_DB_USER')?:'root'),
    (string)(getenv('BRVTAL_TEST_DB_PASS')?:''),$opts);
$root->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4');
try {
    $db=new PDO($dsn.';dbname='.$name,(string)(getenv('BRVTAL_TEST_DB_USER')?:'root'),
        (string)(getenv('BRVTAL_TEST_DB_PASS')?:''),$opts);
    $db->exec('CREATE TABLE events (id INT UNSIGNED PRIMARY KEY,title VARCHAR(160),slug VARCHAR(100),
        status VARCHAR(32),event_date DATETIME,published_at DATETIME NULL) ENGINE=InnoDB');
    $db->exec('CREATE TABLE ticket_buyers (id BIGINT UNSIGNED PRIMARY KEY,
        status VARCHAR(16),email_verified_at DATETIME(6))');
    $db->exec('CREATE TABLE ticket_orders (id BIGINT UNSIGNED PRIMARY KEY,buyer_id BIGINT UNSIGNED,
        event_id INT UNSIGNED,status VARCHAR(16),expires_at_utc DATETIME(6))');
    $db->exec('CREATE TABLE ticket_order_items (id BIGINT PRIMARY KEY,order_id BIGINT UNSIGNED,
        ticket_type_id INT UNSIGNED,quantity INT UNSIGNED)');
    $db->exec('CREATE TABLE ticket_payment_attempts (id BIGINT PRIMARY KEY,
        order_id BIGINT UNSIGNED,status VARCHAR(16))');
    $ddl=preg_replace('/^\s*--[^\n]*$/m','',
        (string)file_get_contents(__DIR__.'/../../database/migration_ticketing_recovery_01.sql'));
    foreach (array_filter(array_map(trim(...),explode(';',(string)$ddl))) as $sql) $db->exec($sql);
    $db->exec((string)file_get_contents(__DIR__.'/../../database/migration_zz_ticketing_recovery_consent_01.sql'));
    $db->exec("INSERT INTO events VALUES (6,'Rave test','prueba','published',DATE_ADD(UTC_TIMESTAMP(),INTERVAL 30 DAY),NULL)");
    $db->exec("INSERT INTO ticket_buyers VALUES
        (3,'active','2026-11-20'),(4,'active','2026-11-20')");
    $db->exec("INSERT INTO ticket_orders VALUES
        (91,3,6,'pending',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 3 DAY)),
        (92,4,6,'pending',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 3 DAY)),
        (93,3,6,'paid',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 3 DAY))");
    $db->exec("INSERT INTO ticket_order_items VALUES (1,91,7,2),(2,92,7,1),(3,93,7,1)");
    $db->exec("INSERT INTO ticket_recovery_consents VALUES
        (4,6,'marketing-v1',UTC_TIMESTAMP(6),NULL,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 30 DAY))");
    $grant = static fn(?int $after=null): ?int => BrvtalRecoveryConsentFixture::grant($db,3,6,true,
        BrvtalRecoveryConsentFixture::policy()['version'],'account',$after);
    $firstGrant=$grant();
    t29($firstGrant!==null,'service grant required');
    $db->exec("INSERT INTO ticket_payment_attempts VALUES (1,91,'pending'),(2,93,'approved')");
    $db->exec("INSERT INTO ticket_orders VALUES (94,3,6,'pending',DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 DAY))");
    $db->exec("INSERT INTO ticket_orders VALUES (95,3,6,'pending',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 3 DAY))");
    $db->exec("INSERT INTO ticket_order_items VALUES (4,94,7,1),(5,95,7,1)");
    $db->exec("INSERT INTO ticket_payment_attempts VALUES (3,95,'approved')");
    $db->exec('ALTER TABLE ticket_buyers ADD email VARCHAR(190) NULL');
    $db->exec("UPDATE ticket_buyers SET email=CONCAT('fixture',id,'@brvtal.invalid')");
    $db->exec('ALTER TABLE ticket_orders ADD public_id BINARY(16) NULL,
        ADD created_at_utc DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6))');
    $db->exec("UPDATE ticket_orders SET public_id=UNHEX(LPAD(HEX(id),32,'0')),
        created_at_utc=DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 60 MINUTE)");
    foreach (['ticketing_mail_outbox_01','ticket_mail_html_01','ticketing_mail_history_01'] as $migration) {
        $db->exec((string)file_get_contents(__DIR__.'/../../database/migration_'.$migration.'.sql'));
    }
    // Real enqueue and history, never delivery. Synthetic configuration only.
    $GLOBALS['config'] = ['ticketing'=>['mail'=>['testing'=>'1','mode'=>'mock']]];
    putenv('BRVTAL_TICKET_MAIL_TESTING=1');
    $db->exec("ALTER TABLE ticket_payment_attempts ADD provider VARCHAR(24) NULL,
        ADD provider_transaction_id VARCHAR(190) NULL");
    $db->exec('CREATE TABLE ticket_payment_webhook_events (attempt_id BIGINT,
        provider_transaction_id VARCHAR(190),signed_status VARCHAR(16))');
    $db->exec('CREATE TABLE ticket_issue_outbox (order_id BIGINT PRIMARY KEY,
        payment_attempt_id BIGINT,state VARCHAR(16))');
    $db->exec('CREATE TABLE ticket_entries (id BIGINT PRIMARY KEY,
        order_item_id BIGINT,status VARCHAR(16))');
    // Real checkout holds expire in 10 minutes. A reminder must fit inside that hold.
    $db->exec("UPDATE ticket_orders SET
        created_at_utc=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 6 MINUTE),
        expires_at_utc=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 4 MINUTE) WHERE id=91");
    $db->exec("INSERT INTO ticket_orders
        (id,buyer_id,event_id,status,expires_at_utc,created_at_utc,public_id)
        VALUES (96,3,6,'pending',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 8 MINUTE),
            DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 2 MINUTE),UNHEX(LPAD(HEX(96),32,'0')))");

    $input=['order_id'=>91,'campaign'=>'noviembre','idempotency_key'=>str_repeat('a',32)];
    $result=brvtalRecoveryPlan($db,7,'superadmin',$input);
    t29($result['state']==='planned' && $result['stage']==='payment_open'
        && !$result['sent'] && !$result['queued'] && !$result['restore_hold'],'planned only');
    t29(brvtalRecoveryPlan($db,7,'superadmin',$input)['replayed'],'idempotent');
    t29(brvtalRecoveryPlan($db,7,'superadmin',array_merge($input,
        ['idempotency_key'=>str_repeat('b',32)]))['reason']==='frequency_limit','debounce');
    t29(brvtalRecoveryPlan($db,7,'superadmin',array_merge($input,
        ['order_id'=>92,'idempotency_key'=>str_repeat('c',32)]))['reason']==='consent_unavailable',
        'legacy projection alone never grants marketing');
    t29(brvtalRecoveryPlan($db,7,'superadmin',array_merge($input,
        ['order_id'=>93,'idempotency_key'=>str_repeat('d',32)]))['reason']==='order_terminal',
        'paid never targeted');
    t29(brvtalRecoveryPlan($db,7,'superadmin',array_merge($input,
        ['order_id'=>94,'idempotency_key'=>str_repeat('e',32)]))['reason']==='checkout_expired',
        'expired selection cannot rearm hold');
    t29(brvtalRecoveryPlan($db,7,'superadmin',array_merge($input,
        ['order_id'=>95,'idempotency_key'=>str_repeat('g',32)]))['reason']==='payment_confirmed',
        'server-approved payment blocks recovery even when order state is still pending');
    t29(count(brvtalRecoveryMetrics($db))===1,'aggregate eligible only');
    $db->exec("UPDATE ticket_recovery_consents SET expires_at_utc=DATE_ADD(expires_at_utc,INTERVAL 1 DAY) WHERE buyer_id=3");
    t29(brvtalRecoveryPlan($db,7,'superadmin',$input)['reason']==='consent_unavailable'
        && brvtalRecoveryMetrics($db)===[],'discordant projection cannot authorize');
    $db->exec("UPDATE ticket_recovery_consents SET expires_at_utc=DATE_SUB(expires_at_utc,INTERVAL 1 DAY) WHERE buyer_id=3");
    $ready=['mode'=>'live','ready'=>true];
    // No new marketing sends from a normal deploy: explicit opt-in gate required.
    putenv('BRVTAL_RECOVERY_ENABLED');
    t29(brvtalRecoverySend($db,7,'superadmin',$input,$ready)['reason']==='recovery_disabled',
        'new commercial campaign defaults OFF');
    putenv('BRVTAL_RECOVERY_ENABLED=1');
    $send=brvtalRecoverySend($db,7,'superadmin',$input,$ready);
    t29($send['state']==='queued' && $send['queued'],'valid opt-in queued');
    $again=brvtalRecoverySend($db,7,'superadmin',$input,$ready);
    t29($again['reason']==='already_reminded','one reminder per order');
    foreach ([92=>'consent_unavailable',93=>'order_not_pending',
              94=>'checkout_expired',95=>'payment_confirmed',
              96=>'outside_window'] as $id=>$reason) {
        $once=brvtalRecoverySend($db,7,'superadmin',
            array_merge($input,['order_id'=>$id]),$ready);
        t29($once['reason']===$reason,"suppression $id");
    }
    t29((int)$db->query("SELECT COUNT(*) FROM ticket_mail_outbox
        WHERE message_key='order:91:abandoned_checkout' AND template_key='reminder'
          AND body_text LIKE '%/compra/%'")->fetchColumn()===1, 'one durable abandonment snapshot');
    // An unrelated old shared key is deliberately not classified from current status.
    $db->exec("UPDATE ticket_orders SET created_at_utc=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 6 MINUTE)
        WHERE id=96");
    $db->beginTransaction();
    $legacyId=brvtal_ticket_mail_enqueue($db,'order:96:reminder','order:96',
        'fixture3@brvtal.invalid','Legacy fixture','Unknown historical purpose');
    $db->commit();
    t29(brvtalRecoverySend($db,7,'superadmin',array_merge($input,['order_id'=>96]),$ready)
        ['reason']==='legacy_reminder_undetermined','legacy suppresses automatic recovery');
    $metrics=brvtalRecoveryLiveMetrics($db)[0];
    t29((int)$metrics['reminders']===1 && (int)$metrics['legacy_undetermined']===1,
        'legacy is not counted as abandonment');
    t29(brvtalRecoverySend($db,7,'superadmin',$input,['mode'=>'disabled','ready'=>false])
        ['reason']==='mail_unavailable','mail mode fail closed');
    try { brvtalRecoveryReminder('Rave','not-a-token'); throw new RuntimeException('token accepted'); }
    catch (DomainException) {}

    $db->exec("UPDATE ticket_orders SET expires_at_utc=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 SECOND) WHERE id=91");
    t29(brvtalRecoveryMetrics($db)===[],'expired checkout hidden from recovery dashboard');
    $db->exec("UPDATE ticket_orders SET expires_at_utc=DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 3 DAY) WHERE id=91");
    t29(count(brvtalRecoveryMetrics($db))===1,'future checkout remains eligible');
    $priorSession=$_SESSION ?? [];
    putenv('BRVTAL_RECOVERY_PREFERENCES_FIXTURE=1');
    $db->exec("INSERT INTO ticket_buyers(id,status,email_verified_at) VALUES
        (5,'guest',NULL),(6,'active',NULL),(7,'blocked',UTC_TIMESTAMP(6))");
    $_SESSION=['buyer_id'=>3];
    $preferences=brvtalRecoveryBuyerPreferences($db,3);
    t29($preferences===[['event_id'=>6,'event_title'=>'Rave test','state'=>'active']],'owner preferences only');
    t29(!brvtalRecoveryBuyerWithdraw($db,3,999),'absent consent cannot be created');
    t29(brvtalRecoveryBuyerPreferences($db,4)===null,'cannot supply another buyer');
    $_SESSION=['buyer_id'=>4];
    t29(brvtalRecoveryBuyerPreferences($db,4)===[['event_id'=>6,'event_title'=>'Rave test','state'=>'unavailable']]
        && !brvtalRecoveryBuyerWithdraw($db,4,999),'legacy is unavailable; foreign scope hidden');
    t29(brvtalRecoveryBuyerWithdraw($db,4,6)&&brvtalRecoveryBuyerPreferences($db,4)[0]['state']==='revoked'
        && !(int)$db->query('SELECT COUNT(*) FROM ticket_recovery_consent_grants WHERE buyer_id=4')->fetchColumn(),
        'legacy withdrawal creates no grant');
    foreach ([5,6,7] as $denied) {
        $_SESSION=['buyer_id'=>$denied];
        t29(brvtalRecoveryBuyerPreferences($db,$denied)===null
            && !brvtalRecoveryBuyerWithdraw($db,$denied,6),'guest/unverified/blocked denied');
    }
    $_SESSION=['buyer_id'=>3,'buyer_checkout_new_order'=>93];
    t29(brvtalRecoveryBuyerPreferences($db,3)===null&&!brvtalRecoveryBuyerWithdraw($db,3,6),'checkout grant denied');
    $_SESSION=['buyer_id'=>3];
    t29(brvtalRecoveryBuyerWithdraw($db,3,6),'optout');
    $revoked=$db->query('SELECT revoked_at_utc FROM ticket_recovery_consents WHERE buyer_id=3 AND event_id=6')->fetchColumn();
    t29(brvtalRecoveryBuyerWithdraw($db,3,6)
        && $db->query('SELECT revoked_at_utc FROM ticket_recovery_consents WHERE buyer_id=3 AND event_id=6')->fetchColumn()===$revoked
        && brvtalRecoveryBuyerPreferences($db,3)[0]['state']==='revoked','idempotent replay');
    t29((int)$db->query('SELECT COUNT(*) FROM ticket_recovery_consents')->fetchColumn()===2
        && $db->query("SELECT revoked_at_utc FROM ticket_recovery_consent_grants WHERE id=$firstGrant")->fetchColumn()===$revoked,
        'withdrawal and replay synchronize ledger, no consent creation');
    $db->exec('DELETE FROM ticket_buyers WHERE id IN (5,6,7)');
    putenv('BRVTAL_RECOVERY_PREFERENCES_FIXTURE');
    t29(brvtalRecoveryBuyerPreferences($db,3)===null,'fixture switch defaults off');
    $_SESSION=$priorSession;
    t29(brvtalRecoveryMetrics($db)===[],'optout removes dashboard count');
    t29(brvtalRecoverySend($db,7,'superadmin',$input,$ready)['reason']==='consent_unavailable',
        'optout blocks marketing');
    // Same order becomes paid, with independent signed payment and issuance proof.
    $db->exec("UPDATE ticket_orders SET status='paid' WHERE id IN (91,96)");
    $db->exec("UPDATE ticket_payment_attempts SET status='approved',provider='wompi',
        provider_transaction_id='fixture-91' WHERE id=1");
    $db->exec("INSERT INTO ticket_payment_attempts VALUES (4,96,'approved','wompi','fixture-96')");
    $db->exec("INSERT INTO ticket_payment_webhook_events VALUES
        (1,'fixture-91','APPROVED'),(4,'fixture-96','APPROVED')");
    $db->exec("INSERT INTO ticket_issue_outbox VALUES (91,1,'done'),(96,4,'done')");
    $db->exec("INSERT INTO ticket_order_items VALUES (6,96,7,1)");
    $db->exec("INSERT INTO ticket_entries VALUES (1,1,'issued'),(2,1,'issued'),(3,6,'issued')");
    $event=['event'=>'Rave test','link'=>'https://brvtal.invalid/buyer/orders'];
    $db->beginTransaction();
    $eventId=brvtal_ticket_mail_queue_order($db,91,'reminder','fixture3@brvtal.invalid',$event);
    t29($eventId!==$send['mail_id'] &&
        $eventId===brvtal_ticket_mail_queue_order($db,91,'reminder','fixture3@brvtal.invalid',$event),
        'paid event reminder distinct and idempotent');
    $db->commit();
    $db->beginTransaction();
    try {
        brvtal_ticket_mail_queue_order($db,96,'reminder','fixture3@brvtal.invalid',$event);
        throw new RuntimeException('legacy event replay accepted');
    } catch (DomainException $error) {
        t29($error->getMessage()==='MAIL_LEGACY_REMINDER_UNDETERMINED','legacy event suppressed');
    } finally { $db->rollBack(); }
    $metrics=brvtalRecoveryLiveMetrics($db)[0];
    t29((int)$metrics['reminders']===1 && (int)$metrics['queued']===1
        && (int)$metrics['legacy_undetermined']===1,'paid event excluded from recovery metrics');
    t29((int)$db->query('SELECT COUNT(*) FROM ticket_mail_outbox')->fetchColumn()===3
        && (int)$db->query("SELECT COUNT(*) FROM ticket_mail_outbox WHERE id=".$legacyId."
            AND body_text='Unknown historical purpose'")->fetchColumn()===1,'legacy row immutable');
    t29(brvtalRecoverySend($db,7,'superadmin',$input,$ready)['reason']==='order_not_pending',
        'paid order cannot queue marketing');

    // #2134: actual persisted queue -> worker -> injected transport, not an enqueue stub.
    $calls = 0;
    $transport = static function () use (&$calls): array {
        ++$calls;
        return ['status'=>200,'body'=>json_encode(['id'=>'fixture-dispatch-'.$calls])];
    };
    $readMail = $db->prepare('SELECT state,last_error_code,provider_message_id FROM ticket_mail_outbox WHERE id=?');
    $expectMail = static function (int $id, string $state, ?string $reason) use ($readMail): void {
        $readMail->execute([$id]);
        $row = $readMail->fetch(PDO::FETCH_ASSOC);
        t29($row['state']===$state && $row['last_error_code']===$reason
            && $row['provider_message_id']===null, 'local terminal state and sanitized reason');
    };
    t29(brvtal_ticket_mail_deliver_one($db,$transport)==='suppressed','paid recovery suppressed');
    $expectMail($send['mail_id'],'suppressed','order_not_pending');
    t29(brvtal_ticket_mail_deliver_one($db,$transport)==='suppressed','ambiguous legacy not replayed');
    $expectMail($legacyId,'suppressed','legacy_reminder_undetermined');
    t29($calls===0,'no provider calls for paid or legacy suppression');
    t29(brvtal_ticket_mail_deliver_one($db,$transport)==='accepted' && $calls===1,
        'scoped transactional reminder unaffected by marketing optout');
    t29((string)$db->query("SELECT delivery_state FROM ticket_mail_history WHERE outbox_id=$eventId")
        ->fetchColumn()==='accepted','transactional receipt linked');

    $freshOrder = static function (int $id) use ($db,$input,$ready,$grant): int {
        if (!BrvtalRecoveryConsentFixture::read($db,3,6)) {
            $after=BrvtalRecoveryConsentFixture::inactiveGeneration($db,3,6);
            t29($after!==null && $grant($after)!==null,'new affirmative generation');
        }
        $db->exec("INSERT INTO ticket_orders (id,buyer_id,event_id,status,expires_at_utc,created_at_utc,public_id)
            VALUES ($id,3,6,'pending',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 4 MINUTE),
                DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 6 MINUTE),UNHEX(LPAD(HEX($id),32,'0')))");
        $result = brvtalRecoverySend($db,7,'superadmin',array_merge($input,['order_id'=>$id]),$ready);
        t29($result['state']==='queued','real recovery queued');
        return $result['mail_id'];
    };
    $cases = [
        101=>['consent_unavailable',null],
        102=>['payment_confirmed',"INSERT INTO ticket_payment_attempts (id,order_id,status) VALUES (102,102,'approved')"],
        103=>['order_not_pending',"UPDATE ticket_orders SET status='cancelled' WHERE id=103"],
        104=>['checkout_expired',"UPDATE ticket_orders SET expires_at_utc=DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 SECOND) WHERE id=104"],
        105=>['outside_window',"UPDATE ticket_orders SET created_at_utc=UTC_TIMESTAMP(6) WHERE id=105"],
    ];
    require_once __DIR__.'/../../ops/ticketing-mail-worker.php';
    foreach ($cases as $orderId=>[$reason,$change]) {
        $id = $freshOrder($orderId);
        if ($orderId===101) {
            brvtal_mail_history_record($db,$id,['order_id'=>101,'buyer_id'=>3,'event_id'=>6,
                'template_key'=>'reminder','actor_kind'=>'admin']);
        }
        if ($change===null) t29(brvtalRecoveryOptOut($db,3,6),'service revocation');
        else $db->exec($change);
        if ($orderId===101) {
            $cycle = brvtal_ticket_mail_worker_cycle(
                static fn()=>['pdo'=>$db,'gate'=>['mail'=>'ready','issue'=>'ready']],
                static fn()=> 'idle', static fn()=> 'idle',
                static fn(PDO $pdo)=>brvtal_ticket_mail_deliver_one($pdo,$transport));
            t29($cycle['output']['state']==='suppressed' && $cycle['exit_code']===0,
                'CLI reports local suppression without provider acceptance or false error');
            t29((string)$db->query("SELECT delivery_state FROM ticket_mail_history WHERE outbox_id=$id")
                ->fetchColumn()==='suppressed','local history suppression');
        } else {
            t29(brvtal_ticket_mail_deliver_one($db,$transport)==='suppressed','pre-dispatch '.$reason);
        }
        $expectMail($id,'suppressed',$reason);
        t29(!brvtal_ticket_mail_redrive($db,$id) && $calls===1,'suppression terminal, no provider');
    }
    t29((string)$db->query("SELECT status FROM ticket_payment_attempts WHERE id=102")->fetchColumn()==='approved',
        'worker does not change Wompi attempt');

    // No generation envelope: even a re-consent cannot authorize an old job.
    $oldId=$freshOrder(106);
    // #2455: real locked order/grant context, but no new persistence or transport.
    require_once __DIR__.'/../../config/ticketing_recovery_envelope.php';
    $material=random_bytes(32);
    $plainJob=['message_key'=>'order:106:abandoned_checkout','related_ref'=>'order:106',
        'recipient_email'=>'fixture3@brvtal.invalid','subject'=>'Synthetic recovery',
        'template_key'=>'reminder','template_version'=>null,
        'body_text'=>'Synthetic bearer for withdrawal only',
        'body_html'=>'<!doctype html><p>Synthetic bearer for withdrawal only</p>'];
    $readEnvelope = static function (callable $work) use ($db): mixed {
        $db->beginTransaction();
        try { return $work(); }
        finally { $db->rollBack(); }
    };
    $beforeEnvelopeCount=(int)$db->query('SELECT COUNT(*) FROM ticket_mail_outbox')->fetchColumn();
    t29(BrvtalRecoveryMailEnvelope::seal($db,$plainJob,$material)===null,'envelope needs a transaction');
    $sealedJob=$readEnvelope(static function () use ($db,$plainJob,$material): array {
        $sealed=BrvtalRecoveryMailEnvelope::seal($db,$plainJob,$material);
        t29($sealed!==null,'current generation seals');
        $job=array_replace($plainJob,$sealed);
        $expected=array_intersect_key($plainJob,$sealed);
        t29(!str_contains($sealed['body_text'],'Synthetic bearer for withdrawal only')
            && !str_contains($sealed['body_html'],'Synthetic bearer for withdrawal only'),'no cleartext body');
        t29(BrvtalRecoveryMailEnvelope::open($db,$job,$material)===$expected,'authenticated pair roundtrip');
        foreach ([null,str_repeat("\0",32),random_bytes(32)] as $wrongKey) {
            t29(BrvtalRecoveryMailEnvelope::open($db,$job,$wrongKey)===null,'invalid envelope key');
        }
        foreach ([
            ['message_key'=>'order:95:abandoned_checkout','related_ref'=>'order:95'],
            ['related_ref'=>'order:95'],['recipient_email'=>'other@brvtal.invalid'],
            ['subject'=>'Other subject'],['template_key'=>'payment_approved'],['template_version'=>1],
            ['body_text'=>$sealed['body_html']],['body_html'=>$plainJob['body_html']],
        ] as $patch) {
            t29(BrvtalRecoveryMailEnvelope::open($db,array_replace($job,$patch),$material)===null,'context or part substitution');
        }
        $tampered=$sealed['body_text'];
        $offset=intdiv(strlen($tampered),2);
        $tampered[$offset]=$tampered[$offset]==='A'?'B':'A';
        t29(BrvtalRecoveryMailEnvelope::open($db,array_replace($job,['body_text'=>$tampered]),$material)===null,
            'ciphertext mutation denied');
        $second=BrvtalRecoveryMailEnvelope::seal($db,$plainJob,$material);
        t29($second!==null && BrvtalRecoveryMailEnvelope::open($db,
            array_replace($job,['body_html'=>$second['body_html']]),$material)===null,'mixed envelope pair denied');
        t29(BrvtalRecoveryMailEnvelope::seal($db,array_replace($plainJob,['body_text'=>str_repeat('a',12001)]),
            $material)===null,'oversized body denied');
        t29(BrvtalRecoveryMailEnvelope::seal($db,$plainJob,null)===null,'missing key denied');
        putenv('BRVTAL_RECOVERY_CONSENT_FIXTURE=0');
        try {
            t29(BrvtalRecoveryMailEnvelope::open($db,$job,$material)===null
                && BrvtalRecoveryMailEnvelope::seal($db,$plainJob,$material)===null,'fixture disabled');
        } finally { putenv('BRVTAL_RECOVERY_CONSENT_FIXTURE=1'); }
        return $job;
    });
    t29(BrvtalRecoveryMailEnvelope::open($db,$sealedJob,$material)===null,'opening needs a transaction');
    t29((int)$db->query('SELECT COUNT(*) FROM ticket_mail_outbox')->fetchColumn()===$beforeEnvelopeCount,
        'primitive never enqueues or persists a bearer');
    t29(brvtalRecoveryOptOut($db,3,6),'withdraw generation before dispatch');
    t29($readEnvelope(static fn()=>BrvtalRecoveryMailEnvelope::open($db,$sealedJob,$material))===null,
        'revoked grant cannot open envelope');
    $after=BrvtalRecoveryConsentFixture::inactiveGeneration($db,3,6);
    t29($grant($after)!==null,'new affirmative action');
    t29($readEnvelope(static fn()=>BrvtalRecoveryMailEnvelope::open($db,$sealedJob,$material))===null,
        'new generation cannot open old envelope');
    $readEnvelope(static function () use ($db,$plainJob,$material): void {
        $new=BrvtalRecoveryMailEnvelope::seal($db,$plainJob,$material);
        t29($new!==null && BrvtalRecoveryMailEnvelope::open($db,array_replace($plainJob,$new),$material)
            ===array_intersect_key($plainJob,$new),'new generation can seal its own envelope');
    });
    t29(brvtalRecoveryMetrics($db)===[],'old preview is not current after reconsent');
    t29(brvtal_ticket_mail_deliver_one($db,$transport)==='suppressed','old job is unbound');
    $expectMail($oldId,'suppressed','recovery_generation_unbound');
    t29($calls===1&&!brvtal_ticket_mail_redrive($db,$oldId),'no commercial transport or redrive');
    // Historical prior attempt with unknown outcome must stay uncertain, not suppressed.
    $retryId=$freshOrder(111);
    $db->exec("UPDATE ticket_mail_outbox SET state='retry',attempts=1,first_attempt_at=UTC_TIMESTAMP(),
        next_attempt_at=UTC_TIMESTAMP() WHERE id=$retryId");
    t29(brvtalRecoveryOptOut($db,3,6),'withdraw before historical retry');
    t29(brvtal_ticket_mail_deliver_one($db,$transport)==='uncertain','retry after optout stays uncertain');
    $expectMail($retryId,'uncertain','receipt_unknown');
    t29($calls===1&&!brvtal_ticket_mail_redrive($db,$retryId),'no repeat request or manual redrive');

    // Preserve real provider-boundary tests on scoped transactional reminders, not commercial mail.
    $transactional = static function (int $id) use ($db,$event): int {
        $db->exec("INSERT INTO ticket_orders (id,buyer_id,event_id,status,expires_at_utc,public_id)
            VALUES ($id,3,6,'paid',DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 1 DAY),UNHEX(LPAD(HEX($id),32,'0')))");
        $db->exec("INSERT INTO ticket_payment_attempts VALUES ($id,$id,'approved','wompi','fixture-$id')");
        $db->exec("INSERT INTO ticket_payment_webhook_events VALUES ($id,'fixture-$id','APPROVED')");
        $db->exec("INSERT INTO ticket_issue_outbox VALUES ($id,$id,'done')");
        $db->exec("INSERT INTO ticket_order_items VALUES ($id,$id,7,1)");
        $db->exec("INSERT INTO ticket_entries VALUES ($id,$id,'issued')");
        $db->beginTransaction();
        $mail=brvtal_ticket_mail_queue_order($db,$id,'reminder','fixture3@brvtal.invalid',$event);
        $db->commit();
        return $mail;
    };
    // Two connections: consent revocation after authorization cannot revoke an
    // already started call. No transaction is held across the external boundary.
    $raceId = $transactional(107);
    t29($grant(BrvtalRecoveryConsentFixture::inactiveGeneration($db,3,6))!==null,'grant before unrelated transactional send');
    $second = new PDO($dsn.';dbname='.$name,(string)(getenv('BRVTAL_TEST_DB_USER')?:'root'),
        (string)(getenv('BRVTAL_TEST_DB_PASS')?:''),$opts);
    $second->exec('SET innodb_lock_wait_timeout=1');
    $raceTransport = static function () use ($db,$second,$transport): array {
        t29(!$db->inTransaction(),'provider invoked outside DB transaction');
        t29(brvtal_ticket_mail_deliver_one($second,$transport)==='idle','second worker cannot claim in-flight job');
        t29(brvtalRecoveryOptOut($second,3,6),'revocation during provider call is not locked out');
        brvtal_mail_history_event($second,'fixture-recovery-race','fixture-race','delivered',
            new DateTimeImmutable('now',new DateTimeZone('UTC')),hash('sha256','fixture-race'));
        return ['status'=>200,'body'=>'{"id":"fixture-race"}'];
    };
    t29(brvtal_ticket_mail_deliver_one($db,$raceTransport)==='accepted','in-flight receipt not mislabeled suppressed');
    t29((string)$db->query("SELECT delivery_state FROM ticket_mail_history WHERE outbox_id=$raceId")
        ->fetchColumn()==='delivered','early webhook reconciled after receipt');
    t29(brvtal_ticket_mail_deliver_one($second,$transport)==='idle' && $calls===1,'no second transport');

    // Existing provider evidence is never overridden, even if consent is valid.
    $receiptId = $freshOrder(108);
    brvtal_mail_history_record($db,$receiptId,['order_id'=>108,'buyer_id'=>3,'event_id'=>6,
        'template_key'=>'reminder','actor_kind'=>'admin']);
    $db->exec("UPDATE ticket_mail_history SET delivery_state='delivered',resend_email_id='fixture-prior'
        WHERE outbox_id=$receiptId");
    t29(brvtal_ticket_mail_deliver_one($db,$transport)==='uncertain','contradictory receipt prevents transport');
    $expectMail($receiptId,'uncertain','receipt_unknown');
    t29((string)$db->query("SELECT delivery_state FROM ticket_mail_history WHERE outbox_id=$receiptId")
        ->fetchColumn()==='delivered' && $calls===1,'prior receipt preserved, no duplicate transport');

    // A 4xx after a retryable 5xx does not erase the first unknown outcome.
    $rejectedId = $transactional(109);
    $rejectCalls = 0;
    $retryThenReject = static function () use (&$rejectCalls): array {
        return ['status'=>++$rejectCalls===1 ? 503 : 400,'body'=>'{}'];
    };
    t29(brvtal_ticket_mail_deliver_one($db,$retryThenReject)==='retry','first response ambiguous');
    $db->exec("UPDATE ticket_mail_outbox SET next_attempt_at=UTC_TIMESTAMP() WHERE id=$rejectedId");
    t29(brvtal_ticket_mail_deliver_one($db,$retryThenReject)==='uncertain','later rejection preserves uncertainty');
    $expectMail($rejectedId,'uncertain','receipt_unknown');
    brvtalRecoveryOptOut($db,3,6);
    t29(!brvtal_ticket_mail_redrive($db,$rejectedId)
        && brvtal_ticket_mail_deliver_one($db,$retryThenReject)==='idle'
        && $rejectCalls===2,'no redrive after ambiguous earlier attempt');
    // Existing failed rows from before this protection remain fail-closed.
    $legacyFailed = $freshOrder(110);
    $db->exec("UPDATE ticket_mail_outbox SET state='failed',attempts=2,
        first_attempt_at=UTC_TIMESTAMP(),last_error_code='provider_rejected' WHERE id=$legacyFailed");
    t29(!brvtal_ticket_mail_redrive($db,$legacyFailed),'legacy multi-attempt failure cannot reset');
    $expectMail($legacyFailed,'uncertain','receipt_unknown');
    t29((int)$db->query("SELECT attempts FROM ticket_mail_outbox WHERE id=$legacyFailed")
        ->fetchColumn()===2,'legacy fencing generation retained');

    putenv('BRVTAL_INTEGRATION_TESTS=0');
    t29(brvtalRecoverySend($db,7,'superadmin',$input,$ready)['reason']==='recovery_disabled',
        'legacy enable flag cannot activate commercial producer outside fixture');
    try {brvtalRecoveryPlan($db,7,'superadmin',$input);throw new RuntimeException('real mode');}
    catch (DomainException $e) {t29($e->getMessage()==='SYNTHETIC_ONLY','real mode blocked');}
    putenv('BRVTAL_RECOVERY_ENABLED');
    putenv('BRVTAL_INTEGRATION_TESTS=1');
    t29((int)$db->query('SELECT COUNT(*) FROM ticket_recovery_previews')->fetchColumn()===1,
        'one preview, no duplicate');
} finally {
    $root->exec('DROP DATABASE IF EXISTS '.$name);
}
echo "T29 consent, payment, retry, dedupe, expiry and optout synthetic OK.\n";
