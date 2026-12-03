<?php
declare(strict_types=1);
// @brvtal-ci database
require_once __DIR__.'/../../config/ticketing_event_notice_dispatch.php';
require_once __DIR__.'/../../ops/ticketing-mail-worker.php';
function dispatchCheck(bool $ok,string $why): void {if (!$ok) throw new RuntimeException('T2094: '.$why);}
function dispatchReject(callable $call,string $why,string $code='NOTICE_CONFLICT'): void {
    try {$call();} catch (DomainException $e) {dispatchCheck($e->getMessage()===$code,$why);return;}
    throw new RuntimeException('T2094 accepted: '.$why);
}
$prefix=(string)getenv('BRVTAL_TEST_DB_NAME');
dispatchCheck(getenv('BRVTAL_INTEGRATION_TESTS')==='1'&&getenv('BRVTAL_TEST_DB_HOST')==='127.0.0.1'
    && preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D',$prefix)&&strlen($prefix)<=40,'isolated loopback required');
$port=(int)(getenv('BRVTAL_TEST_DB_PORT')?:3306);$user=(string)getenv('BRVTAL_TEST_DB_USER');$pass=(string)getenv('BRVTAL_TEST_DB_PASS');
$dsn="mysql:host=127.0.0.1;port=$port;charset=utf8mb4";$name=$prefix.'_dispatch_'.bin2hex(random_bytes(4));
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO($dsn,$user,$pass,$opts);$server->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4');
$quota=brvtalNoticeFixtureQuota($name);
putenv('BRVTAL_TICKET_MAIL_TESTING=1');putenv('BRVTAL_TICKET_MAIL_MODE=mock');putenv('BRVTAL_TICKET_MAIL_ALLOW_LIVE=0');
$key=bin2hex(random_bytes(32));putenv('BRVTAL_EVENT_NOTICE_FIXTURE_HMAC_KEY='.$key);putenv('BRVTAL_EVENT_NOTICE_FIXTURE_POLICY=fixture-v1');
try {
    $db=new PDO($dsn.';dbname='.$name,$user,$pass,$opts);$other=new PDO($dsn.';dbname='.$name,$user,$pass,$opts);
    $ddl=[
        'events'=>'id INT UNSIGNED PRIMARY KEY,title VARCHAR(180),event_date DATETIME,venue VARCHAR(180),venue_address VARCHAR(300),city VARCHAR(120),status VARCHAR(20),visibility VARCHAR(20),updated_at DATETIME',
        'admins'=>'id INT UNSIGNED PRIMARY KEY,staff_role VARCHAR(30),is_active TINYINT,credential_epoch BIGINT',
        'ticket_buyers'=>'id BIGINT UNSIGNED PRIMARY KEY,email VARCHAR(190),status VARCHAR(20)',
        'event_ticket_types'=>'id INT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED',
        'ticket_orders'=>'id BIGINT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED,buyer_id BIGINT UNSIGNED,status VARCHAR(20),currency CHAR(3),total_cop BIGINT,INDEX(event_id)',
        'ticket_order_items'=>'id BIGINT PRIMARY KEY,order_id BIGINT,event_id INT,ticket_type_id INT,quantity INT,currency CHAR(3),subtotal_cop BIGINT,unit_price_cop BIGINT',
        'ticket_entries'=>'id BIGINT PRIMARY KEY,order_item_id BIGINT,event_id INT,ticket_type_id INT,unit_number INT,status VARCHAR(20)',
        'ticket_payment_attempts'=>'id BIGINT PRIMARY KEY,order_id BIGINT,status VARCHAR(20),provider VARCHAR(20),gross_amount_cop BIGINT,provider_reference VARCHAR(190),provider_transaction_id VARCHAR(190)',
        'ticket_payment_webhook_events'=>'attempt_id BIGINT,provider_transaction_id VARCHAR(190),signed_status VARCHAR(20)',
        'ticket_courtesy_invites'=>'id BIGINT PRIMARY KEY,order_id BIGINT,event_id INT,origin VARCHAR(20),recipient_digest CHAR(64),entry_id BIGINT,ticket_type_id INT,status VARCHAR(20)',
        'ticket_inventory_holds'=>'id BIGINT PRIMARY KEY,order_id BIGINT,event_id INT,ticket_type_id INT,kind VARCHAR(20),status VARCHAR(20),quantity INT,expires_at_utc DATETIME',
        'ticket_pos_sales'=>'id BIGINT PRIMARY KEY,order_id BIGINT',
        'ticket_pos_shifts'=>'id BIGINT PRIMARY KEY,event_id INT,operator_admin_id INT',
        'ticket_order_notes'=>'id BIGINT PRIMARY KEY,order_id BIGINT,actor_admin_id INT,note_text VARCHAR(255)',
        'ticket_promo_redemptions'=>'order_id BIGINT,buyer_id BIGINT,event_id INT,ticket_type_id INT,quantity INT,subtotal_cop BIGINT,discount_cop BIGINT,total_cop BIGINT',
    ];
    foreach ($ddl as $table=>$cols) $db->exec("CREATE TABLE $table ($cols) ENGINE=InnoDB");
    foreach (['migration_ticketing_refund_events_01.sql','migration_mail_templates_01.sql','migration_ticketing_mail_outbox_01.sql','migration_ticket_mail_html_01.sql','migration_ticketing_mail_history_01.sql','migration_zz_ticketing_event_notices_01.sql'] as $file) {
        $sql=preg_replace('/^\h*--[^\r\n]*$/m','',(string)file_get_contents(__DIR__.'/../../database/'.$file));
        foreach(explode(';',$sql) as $stmt) if(trim($stmt)!=='') $db->exec($stmt);
    }
    $db->exec("INSERT INTO admins VALUES(1,'superadmin',1,1),(2,'owner',1,1),(3,'admin',1,1),(4,'door',1,1)");
    for($id=1;$id<=8;$id++){
        $db->exec("INSERT INTO events VALUES($id,'Fixture $id','2026-12-30','Fixture','Fixture','Fixture','published','public','2026-12-01')");
        $db->exec("INSERT INTO ticket_refund_event_decisions VALUES($id,'cancelled',1,'2026-12-01')");
        $db->exec("INSERT INTO event_ticket_types VALUES($id,$id)");
        $db->exec("INSERT INTO ticket_buyers VALUES($id,'fixture$id@example.test','active')");
        $db->exec("INSERT INTO ticket_orders VALUES($id,$id,$id,'paid','COP',100)");
        $db->exec("INSERT INTO ticket_order_items VALUES($id,$id,$id,$id,1,'COP',100,100)");
        $db->exec("INSERT INTO ticket_entries VALUES($id,$id,$id,$id,1,'issued')");
        $db->exec("INSERT INTO ticket_payment_attempts VALUES($id,$id,'approved','wompi',100,'ref-$id','tx-$id')");
        $db->exec("INSERT INTO ticket_payment_webhook_events VALUES($id,'tx-$id','APPROVED')");
    }
    $copy=brvtal_mail_template_definition('event_cancelled','ticketing')['defaults'];
    $db->exec("INSERT INTO mail_template_registry(id,template_key,scope,published_version_id) VALUES(1,'event_cancelled','ticketing',1)");
    $version=$db->prepare("INSERT INTO mail_template_versions(id,template_id,version_number,kind,document_json,author_admin_id,first_published_at) VALUES(?,1,?,'draft',?,1,'2026-12-01')");
    // Version row IDs intentionally differ from their publication ordinals.
    $version->execute([1,7,json_encode($copy,JSON_THROW_ON_ERROR)]);
    $newCopy=$copy;$newCopy['subject']='Plantilla posterior {{event_name}}';
    $version->execute([2,9,json_encode($newCopy,JSON_THROW_ON_ERROR)]);
    // Four confirmed recipients in event 1, with one additional purchase of buyer 1.
    foreach ([4,5] as $id) {
        $db->exec("UPDATE ticket_orders SET event_id=1 WHERE id=$id");
        $db->exec("UPDATE ticket_order_items SET event_id=1,ticket_type_id=1 WHERE id=$id");
        $db->exec("UPDATE ticket_entries SET event_id=1,ticket_type_id=1 WHERE id=$id");
    }
    $db->exec("INSERT INTO ticket_orders VALUES(10,1,1,'paid','COP',100)");
    $db->exec("INSERT INTO ticket_order_items VALUES(10,10,1,1,1,'COP',100,100)");
    $db->exec("INSERT INTO ticket_entries VALUES(10,10,1,1,1,'issued')");
    $db->exec("INSERT INTO ticket_payment_attempts VALUES(10,10,'approved','wompi',100,'ref-10','tx-10')");
    $db->exec("INSERT INTO ticket_payment_webhook_events VALUES(10,'tx-10','APPROVED')");
    $db->exec("INSERT INTO ticket_buyers VALUES(11,'fixture11@example.test','active')");
    $db->exec("INSERT INTO ticket_orders VALUES(11,1,11,'paid','COP',100)");
    $db->exec("INSERT INTO ticket_order_items VALUES(11,11,1,1,1,'COP',100,100)");
    $db->exec("INSERT INTO ticket_entries VALUES(11,11,1,1,1,'issued')");
    $db->exec("INSERT INTO ticket_payment_attempts VALUES(11,11,'approved','wompi',100,'ref-11','tx-11')");
    $db->exec("INSERT INTO ticket_payment_webhook_events VALUES(11,'tx-11','APPROVED')");
    $confirm=static function(int $event)use($db):int {
        $draft=brvtalNoticeMutate($db,1,1,['action'=>'draft','event_id'=>$event,'revision'=>0]);
        brvtalNoticeMutate($db,1,1,['action'=>'confirm','event_id'=>$event,'revision'=>1,'audience_hmac'=>$draft['audience_hmac']]);
        return (int)brvtalNoticeRow($db,'SELECT id FROM ticket_event_notices WHERE event_id=?',[$event])['id'];
    };
    $n1=$confirm(1);$n2=$confirm(2);$n3=$confirm(3);$n6=$confirm(6);$n7=$confirm(7);$n8=$confirm(8);
    $outboxes=static fn()=>(int)$db->query('SELECT COUNT(*) FROM ticket_mail_outbox')->fetchColumn();
    $history=static fn()=>(int)$db->query('SELECT COUNT(*) FROM ticket_mail_history')->fetchColumn();
    $intent=static fn(int $notice,int $buyer)=>brvtalNoticeRow($db,'SELECT intent_state,outbox_id FROM ticket_event_notice_recipients WHERE notice_id=? AND buyer_id=?',[$notice,$buyer]);
    dispatchCheck($outboxes()===0&&$history()===0,'confirmation does not enqueue');
    putenv('BRVTAL_TICKET_MAIL_MODE=disabled');
    dispatchCheck(brvtalNoticeDispatch($db,$n1,1)['state']==='deferred'&&$outboxes()===0,'disabled keeps pending');
    putenv('BRVTAL_TICKET_MAIL_MODE=mock');putenv('BRVTAL_TICKET_MAIL_ALLOW_LIVE=1');
    dispatchCheck(brvtalNoticeDispatch($db,$n1,1)['state']==='deferred','live config not permitted');
    putenv('BRVTAL_TICKET_MAIL_ALLOW_LIVE=0');
    putenv('BRVTAL_EVENT_NOTICE_FIXTURE_POLICY=other');
    dispatchReject(static fn()=>brvtalNoticeDispatch($db,$n1,1),'wrong policy','NOTICE_SANDBOX_ONLY');
    putenv('BRVTAL_EVENT_NOTICE_FIXTURE_POLICY=fixture-v1');
    $db->exec('UPDATE mail_template_registry SET published_version_id=2 WHERE id=1');
    $db->exec("UPDATE ticket_buyers SET email='changed@example.test' WHERE id=5");
    // A new buyer after confirmation must never enter this revision.
    $db->exec("INSERT INTO ticket_buyers VALUES(9,'fixture9@example.test','active')");
    $db->exec("INSERT INTO ticket_orders VALUES(9,1,9,'paid','COP',100)");
    $db->exec("INSERT INTO ticket_order_items VALUES(9,9,1,1,1,'COP',100,100)");
    $db->exec("INSERT INTO ticket_entries VALUES(9,9,1,1,1,'issued')");
    $db->exec("INSERT INTO ticket_payment_attempts VALUES(9,9,'approved','wompi',100,'ref-9','tx-9')");
    $db->exec("INSERT INTO ticket_payment_webhook_events VALUES(9,'tx-9','APPROVED')");
    // #2092's FK protects a confirmed witness against cross-association.
    try {$db->exec("UPDATE ticket_orders SET event_id=1 WHERE id=8");throw new RuntimeException('cross-event accepted');}
    catch(PDOException $e){dispatchCheck((int)$e->errorInfo[1]===1451,'cross-event witness blocked');}
    // Independent connections contend on the same revision; no double enqueue.
    $other->exec('SET SESSION innodb_lock_wait_timeout=1');
    $db->beginTransaction();$db->query("SELECT id FROM ticket_event_notices WHERE id=$n1 FOR UPDATE");
    try {brvtalNoticeDispatch($other,$n1,1);throw new RuntimeException('lock bypass');}
    catch(PDOException $e){dispatchCheck((int)$e->errorInfo[1]===1205&&!$other->inTransaction(),'second worker fenced');}
    finally {$db->rollBack();}
    // Failure before commit rolls outbox, history and intent back together.
    $db->exec("CREATE TRIGGER reject_fence BEFORE UPDATE ON ticket_event_notice_recipients FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    try {brvtalNoticeDispatch($db,$n2,1);throw new RuntimeException('partial dispatch');}
    catch(PDOException $e){dispatchCheck((int)$e->errorInfo[1]===1644,'rollback before commit');}
    $db->exec('DROP TRIGGER reject_fence');
    dispatchCheck($outboxes()===0&&$history()===0&&$intent($n2,2)['intent_state']==='pending','atomic rollback');
    // One broken history row must not discard the other recipients.
    $db->exec("CREATE TRIGGER reject_history BEFORE INSERT ON ticket_mail_history FOR EACH ROW
        BEGIN IF NEW.buyer_id=4 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END");
    $first=brvtalNoticeDispatch($db,$n1,1,1);
    dispatchCheck(count($first['results'])===1&&$first['results'][0]['state']==='enqueued','bounded batch');
    $rest=brvtalNoticeDispatch($other,$n1,1);
    dispatchCheck(array_column($rest['results'],'state')===['error','suppressed','enqueued'],'isolated failure and changed mailbox');
    $db->exec('DROP TRIGGER reject_history');
    dispatchCheck(brvtalNoticeDispatch($db,$n1,1)['results']===[]&&$outboxes()===2&&$history()===2,'replay after commit');
    $mail=$db->query('SELECT * FROM ticket_mail_outbox ORDER BY id')->fetch();
    $audit=$db->query('SELECT * FROM ticket_mail_history ORDER BY id')->fetch();
    dispatchCheck($mail['message_key']==="event_notice:$n1:1:1"&&$mail['related_ref']==='event:1'
        &&$mail['template_key']==='event_cancelled'&&(int)$mail['template_version']===1
        &&!str_contains($mail['subject'],'Plantilla posterior')&&$mail['state']==='queued','pinned template and stable key');
    dispatchCheck((int)$audit['event_id']===1&&(int)$audit['buyer_id']===1&&$audit['order_id']===null
        &&$audit['ticket_id']===null&&$audit['delivery_state']==='queued'&&$audit['resend_email_id']===null
        &&(int)$audit['outbox_id']===(int)$intent($n1,1)['outbox_id'],'history scoped without fake order');
    $db->exec("UPDATE events SET title='Changed' WHERE id=3");
    dispatchReject(static fn()=>brvtalNoticeDispatch($db,$n3,1),'event drift','NOTICE_SNAPSHOT_UNAVAILABLE');
    $db->exec("UPDATE events SET title='Fixture 3' WHERE id=3");
    $db->exec("UPDATE admins SET staff_role='door' WHERE id=1");
    dispatchReject(static fn()=>brvtalNoticeDispatch($db,$n3,1),'role revoked','NOTICE_FORBIDDEN');
    $db->exec("UPDATE admins SET staff_role='superadmin' WHERE id=1");
    for($i=0;$i<5;$i++)dispatchCheck(brvtal_public_abuse_mail_limit('fixture6@example.test',$quota)['allowed'],'fill quota');
    $limited=brvtalNoticeDispatch($db,$n6,1);
    dispatchCheck($limited['results'][0]['reason']==='rate_limited'&&$intent($n6,6)['intent_state']==='pending','quota defers');
    $rate=json_decode(file_get_contents($quota),true,flags:JSON_THROW_ON_ERROR);
    $rate['recipient:'.hash('sha256','fixture6@example.test')]=[time()-3601];
    file_put_contents($quota,json_encode($rate,JSON_THROW_ON_ERROR));
    dispatchCheck(brvtalNoticeDispatch($db,$n6,1)['results'][0]['state']==='enqueued','deferred retry');
    // Existing conflicting key is not adopted or overwritten.
    $db->beginTransaction();
    $bad=brvtal_ticket_mail_enqueue($db,"event_notice:$n7:1:7",'event:1','fixture7@example.test','wrong','wrong');
    $db->commit();
    dispatchCheck(brvtalNoticeDispatch($db,$n7,1)['results'][0]['state']==='error'
        &&$intent($n7,7)['outbox_id']===null&&$history()===3,'cross-scope outbox conflict');
    $copy['subject']='Cambio no autorizado {{event_name}}';
    $db->prepare('UPDATE mail_template_versions SET document_json=? WHERE id=1')->execute([json_encode($copy,JSON_THROW_ON_ERROR)]);
    dispatchReject(static fn()=>brvtalNoticeDispatch($db,$n8,1),'tampered frozen content','NOTICE_SNAPSHOT_UNAVAILABLE');
    dispatchCheck((int)$db->query("SELECT COUNT(*) FROM ticket_mail_outbox WHERE attempts<>0 OR provider_message_id IS NOT NULL OR accepted_at IS NOT NULL")->fetchColumn()===0,'zero transport');

    // #2095: existing worker cycle, real isolated ledger and mock-only delivery.
    $cycle=static fn(string $flag, callable $mail)=>brvtal_ticket_mail_worker_cycle(
        static fn()=>['pdo'=>$db,'gate'=>['mail'=>'ready','issue'=>'ready'],'notice_config'=>$flag],
        static fn(PDO $pdo)=>'approved',static fn(PDO $pdo)=>'idle',$mail);
    $before=$outboxes();
    putenv('BRVTAL_EVENT_NOTICE_WORKER_ENABLED=0');
    $off=$cycle('0',static fn(PDO $pdo)=>'idle');
    dispatchCheck($off['output']['notices']==='disabled'&&$off['exit_code']===0&&$outboxes()===$before
        &&$intent($n2,2)['intent_state']==='pending','OFF does not enqueue');
    putenv('BRVTAL_EVENT_NOTICE_WORKER_ENABLED=1');
    // Tampered pinned content fails the stage but reconciliation and mail continue.
    $badCycle=$cycle('1',static fn(PDO $pdo)=>'idle');
    dispatchCheck($badCycle['output']['notices']==='unavailable'&&$badCycle['output']['reconcile']==='approved'
        &&$badCycle['output']['state']==='idle'&&$badCycle['exit_code']===1,'isolated stage failure');
    $original=brvtal_mail_template_definition('event_cancelled','ticketing')['defaults'];
    $db->prepare('UPDATE mail_template_versions SET document_json=? WHERE id=1')->execute([json_encode($original,JSON_THROW_ON_ERROR)]);
    $beforeProgress=brvtalNoticeProgress($db,1,1,1);
    dispatchCheck($beforeProgress['counts']['queued']===2&&$beforeProgress['counts']['error']===1
        &&$beforeProgress['counts']['suppressed']===1&&$beforeProgress['attempt_count']===0,'exclusive initial recipients');
    // A mismatched outbox must not be adopted even if its ID equals the pinned version ordinal.
    $versionId=(int)$intent($n1,1)['outbox_id'];
    $setVersion=$db->prepare('UPDATE ticket_mail_outbox SET template_version=? WHERE id=?');
    $setVersion->execute([7,$versionId]);
    $mismatch=brvtalNoticeProgress($db,1,1,1);
    dispatchCheck($mismatch['counts']['unknown']===1&&$mismatch['counts']['queued']===1
        &&$mismatch['attempt_count']===0&&array_sum($mismatch['counts'])===4,'ordinal is not a valid version ID');
    $setVersion->execute([1,$versionId]);
    dispatchCheck(brvtalNoticeProgress($db,1,1,1)===$beforeProgress,'pinned ID restores progress');
    dispatchReject(static fn()=>brvtalNoticeProgress($db,1,1,3),'mail-only role denied','FORBIDDEN');
    dispatchReject(static fn()=>brvtalNoticeProgress($db,1,1,4),'door role denied','FORBIDDEN');
    $receipt='mock-'.hash('sha256',"event_notice:$n1:1:1");
    $when=new DateTimeImmutable('2026-12-03T00:00:00Z');
    $hash=str_repeat('a',64);
    brvtal_mail_history_event($db,'fixture-early',$receipt,'delivered',$when,$hash);
    brvtal_mail_history_event($db,'fixture-early',$receipt,'delivered',$when,$hash);
    $send=static fn(PDO $pdo)=>brvtal_ticket_mail_deliver_one($pdo);
    $run=$cycle('1',$send);
    dispatchCheck($run['output']['notices']==='enqueued'&&$run['output']['state']==='accepted'
        &&$intent($n2,2)['intent_state']==='enqueued','real cycle enqueues and mock delivers');
    $cycle('1',$send);
    $accepted=brvtalNoticeProgress($db,1,1,2);
    dispatchCheck($accepted['counts']['delivered']===1&&$accepted['counts']['accepted']===1
        &&$accepted['attempt_count']===2&&array_sum($accepted['counts'])===4,'receipt vs delivery and attempts');
    $receipt2='mock-'.hash('sha256',"event_notice:$n1:1:11");
    brvtal_mail_history_event($db,'fixture-late',$receipt2,'bounced',$when,str_repeat('b',64));
    brvtal_mail_history_event($db,'fixture-older',$receipt2,'accepted',$when,str_repeat('c',64));
    $after=brvtalNoticeProgress($db,1,1,1);
    dispatchCheck($after['counts']['bounced']===1&&$after['counts']['delivered']===1
        &&array_sum($after['counts'])===4,'late terminal wins');
    $id6=(int)$intent($n6,6)['outbox_id'];
    $db->exec("UPDATE ticket_mail_outbox SET state='sending',attempts=5,locked_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE id=$id6");
    brvtal_ticket_mail_reconcile_stale($db);
    $uncertain=brvtalNoticeProgress($db,6,1,1);
    dispatchCheck($uncertain['counts']['uncertain']===1&&$uncertain['attempt_count']===5
        &&$uncertain['recipients'][0]['provider']==='none','no receipt is not delivered');
    $before=$outboxes();
    $replay=$cycle('1',static fn(PDO $pdo)=>'idle');
    dispatchCheck($replay['output']['notices']==='idle'&&$outboxes()===$before,'worker replay idempotent');
    dispatchCheck(!preg_match('/example\\.test|recipient_digest|body_html|mock-|audience_hmac/',json_encode($after,JSON_THROW_ON_ERROR)),'no PII or provider receipt in projection');
} finally {
    if(isset($db)&&$db->inTransaction())$db->rollBack();
    $server->exec('DROP DATABASE '.$name);
    foreach(glob($quota.'*')?:[] as $file)if(is_file($file))unlink($file);
}
echo "BRVTAL_MARKED_DATABASE_PASS: ticketing-event-notice-dispatch.php\n";
