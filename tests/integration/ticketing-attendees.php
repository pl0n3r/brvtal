<?php
declare(strict_types=1);
require_once __DIR__.'/../../config/ticketing_attendees.php';

function attendeesAssert(bool $ok,string $why): void { if (!$ok) throw new RuntimeException($why); }
function attendeesReject(callable $fn,string $class): void {
    try { $fn(); } catch (Throwable $e) { if ($e instanceof $class) return; throw $e; }
    throw new RuntimeException('Expected rejection');
}
foreach ([[],['event_id'=>'0'],['event_id'=>'01'],['event_id'=>['1']],['event_id'=>'1','q'=>'a@example.test'],
    ['event_id'=>'1','limit'=>'51'],['event_id'=>'1','folio'=>'BRVTAL:T1:secret'],
    ['event_id'=>'1','status'=>'paid'],['event_id'=>'1','format'=>'csv'],
    ['event_id'=>'1','cursor'=>'E1-01']] as $bad) attendeesReject(fn()=>brvtalAttendeesFilters($bad),InvalidArgumentException::class);
if (getenv('BRVTAL_INTEGRATION_TESTS')!=='1') { echo "Attendee filters OK; database fixture skipped.\n"; exit(0); }
putenv('BRVTAL_TICKET_ATTENDEES_FIXTURE=1');
$prefix=(string)getenv('BRVTAL_TEST_DB_NAME');
attendeesAssert(brvtalAttendeesFixture($prefix)&&!brvtalAttendeesFixture('brvtal'),'disposable fixture only');
$name=$prefix.'_attendees_'.bin2hex(random_bytes(4));
$dsn='mysql:host='.(getenv('BRVTAL_TEST_DB_HOST')?:'127.0.0.1').';port='.(getenv('BRVTAL_TEST_DB_PORT')?:3306).';charset=utf8mb4';
$user=getenv('BRVTAL_TEST_DB_USER')?:'root'; $pass=getenv('BRVTAL_TEST_DB_PASS')?:'';
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$root=new PDO($dsn,$user,$pass,$opts); $root->exec('CREATE DATABASE '.$name);
try {
    $db=new PDO($dsn.';dbname='.$name,$user,$pass,$opts);
    foreach (['CREATE TABLE events(id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB',
        'CREATE TABLE admins(id INT UNSIGNED PRIMARY KEY,staff_role VARCHAR(32),is_active TINYINT) ENGINE=InnoDB',
        'CREATE TABLE event_ticket_types(id INT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED) ENGINE=InnoDB',
        'INSERT INTO events VALUES (1),(2),(3)',
        "INSERT INTO admins VALUES (1,'door',1),(2,'door',1),(3,'viewer',1),(4,'door',0),(5,'admin',1)",
        'INSERT INTO event_ticket_types VALUES (11,1),(12,1),(21,2)'] as $sql) $db->exec($sql);
    foreach (['orders_01','reservations_01','entries_01','webhook_01','courtesy_01','refunds_01','entry_holders_01'] as $migration) {
        $sql=(string)file_get_contents(__DIR__.'/../../database/migration_ticketing_'.$migration.'.sql');
        foreach (array_filter(array_map(trim(...),explode(';',(string)preg_replace('/^\s*--[^\r\n]*$/m','',$sql)))) as $statement) $db->exec($statement);
    }
    $db->exec("INSERT INTO ticket_buyers(id,public_id,email,status) VALUES(1,RANDOM_BYTES(16),'private@example.test','active')");
    foreach ([[1,1,11,4,'paid',40000],[2,1,12,1,'draft',0],[3,2,21,1,'paid',10000],[4,1,11,1,'draft',0]] as [$id,$event,$type,$qty,$state,$total]) {
        $db->prepare("INSERT INTO ticket_orders(id,public_id,buyer_id,event_id,checkout_key_hash,status,total_cop) VALUES(?,RANDOM_BYTES(16),1,?,SHA2(?,256),?,?)")
            ->execute([$id,$event,'order'.$id,$state,$total]);
        $db->prepare("INSERT INTO ticket_order_items(id,order_id,event_id,ticket_type_id,ticket_name_snapshot,quantity,unit_price_cop,subtotal_cop) VALUES(?,?,?,?,'synthetic',?,?,?)")
            ->execute([$id,$id,$event,$type,$qty,intdiv($total,$qty),$total]);
        if ($state==='paid') {
            $db->prepare("INSERT INTO ticket_payment_attempts(id,order_id,provider,provider_reference,provider_transaction_id,idempotency_key_hash,status,gross_amount_cop) VALUES(?,?,'wompi',?,?,SHA2(?,256),'approved',?)")
                ->execute([$id,$id,'ref'.$id,'tx'.$id,'attempt'.$id,$total]);
            $db->prepare("INSERT INTO ticket_payment_webhook_events(attempt_id,provider_transaction_id,event_checksum,signed_status,event_timestamp) VALUES(?,?,SHA2(?,256),'APPROVED',1)")
                ->execute([$id,'tx'.$id,'signed'.$id]);
            $db->prepare("INSERT INTO ticket_issue_outbox(order_id,payment_attempt_id,state) VALUES(?,?,'done')")->execute([$id,$id]);
        }
    }
    foreach ([[1,1,1,11,1,'issued'],[2,1,1,11,2,'used'],[3,1,1,11,3,'revoked'],[4,1,1,11,4,'refunded'],
        [5,2,1,12,1,'issued'],[6,3,2,21,1,'issued'],[7,4,1,11,1,'issued']] as [$id,$item,$event,$type,$unit,$state]) {
        $revoked=in_array($state,['revoked','refunded'],true);
        $db->prepare("INSERT INTO ticket_entries(id,public_id,order_item_id,event_id,ticket_type_id,unit_number,status,issued_at_utc,used_at_utc,revoked_at_utc) VALUES(?,RANDOM_BYTES(16),?,?,?,?,?,'2026-11-01',?,?)")
            ->execute([$id,$item,$event,$type,$unit,$state,$state==='used'?'2026-11-02':null,$revoked?'2026-11-02':null]);
        $db->prepare("INSERT INTO ticket_entry_credentials(entry_id,version,token_hash,status,created_at_utc,revoked_at_utc) VALUES(?,1,UNHEX(SHA2(?,256)),?,'2026-11-01',?)")
            ->execute([$id,'secret'.$id,$revoked?'revoked':'active',$revoked?'2026-11-02':null]);
    }
    $db->exec("INSERT INTO ticket_checkins(request_id,event_id,entry_id,credential_version,operator_admin_id,device_id,outcome,attempted_at_utc) VALUES(RANDOM_BYTES(16),1,2,1,1,'fixture','accepted','2026-11-02')");
    $db->exec("INSERT INTO ticket_courtesy_invites(event_id,ticket_type_id,order_id,entry_id,category,recipient_digest,request_digest,reason,authorized_by) VALUES(1,12,2,5,'staff',SHA2('recipient',256),SHA2('request',256),'Private reason',5)");
    $db->exec("INSERT INTO ticket_inventory_holds(order_id,event_id,ticket_type_id,quantity,kind,status,expires_at_utc) VALUES(2,1,12,1,'courtesy','consumed','2026-12-01')");
    $db->exec("INSERT INTO ticket_refunds(id,order_id,buyer_id,event_id,request_hash,selection_hash,reason,amount_cop,status) VALUES(1,1,1,1,SHA2('request',256),SHA2('selection',256),'private',10000,'refunded')");
    $db->exec('INSERT INTO ticket_refund_entries VALUES(1,4,10000)');
    $db->exec("INSERT INTO ticket_refund_adjustments(refund_id,order_id,event_id,amount_cop) VALUES(1,1,1,10000)");
    $snapshot=static function() use ($db):string {
        $all=[]; foreach (['ticket_entries','ticket_entry_credentials','ticket_orders','ticket_checkins','ticket_courtesy_invites','ticket_refunds'] as $table) {
            $all[]=$db->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
        }
        return serialize($all);
    };
    $before=$snapshot(); $f=['event_id'=>'1'];
    $page=brvtalAttendeesRead($db,1,$f);
    attendeesAssert(array_column($page['rows'],'folio')===['E1-7','E1-5','E1-4','E1-3','E1-2','E1-1'],'event isolation');
    attendeesAssert(array_column($page['rows'],'status')===['unknown','issued','refunded','revoked','used','issued'],'canonical evidence');
    attendeesAssert($page['rows'][1]['kind']==='courtesy'&&$page['rows'][5]['kind']==='purchase','legitimate origins');
    attendeesAssert($page===brvtalAttendeesRead($db,2,$f)&&$page===brvtalAttendeesRead($db,5,$f),'global door and existing admin capability');
    foreach ($page['rows'] as $row) attendeesAssert(array_keys($row)===['folio','ticket_type_id','kind','status'],'minimal allowlist');
    $first=brvtalAttendeesRead($db,1,$f+['limit'=>'2']); $all=$first['rows'];
    while ($first['has_more']) { $first=brvtalAttendeesRead($db,1,$f+['limit'=>'2','cursor'=>$first['next_cursor']]); $all=array_merge($all,$first['rows']); }
    attendeesAssert($all===$page['rows'],'stable pagination');
    attendeesAssert(brvtalAttendeesRead($db,1,$f+['ticket_type_id'=>'12','status'=>'issued'])['rows']===[$page['rows'][1]],'type and state');
    attendeesAssert(brvtalAttendeesRead($db,2,['event_id'=>'2'])['rows'][0]['folio']==='E2-6','second event');
    foreach ([$f+['folio'=>'E2-6'],$f+['folio'=>'E1-6'],$f+['cursor'=>'E1-6'],['event_id'=>'3']] as $empty)
        attendeesAssert(brvtalAttendeesRead($db,1,$empty)===['rows'=>[],'has_more'=>false,'next_cursor'=>null],'no foreign existence');
    foreach ([0,3,4,999] as $actor) attendeesReject(fn()=>brvtalAttendeesRead($db,$actor,$f),DomainException::class);
    $db->exec("UPDATE admins SET staff_role='viewer' WHERE id=2");
    attendeesReject(fn()=>brvtalAttendeesRead($db,2,$f),DomainException::class);
    putenv('BRVTAL_TICKET_ATTENDEES_FIXTURE=0');
    attendeesReject(fn()=>brvtalAttendeesRead($db,1,$f),DomainException::class);
    attendeesAssert($snapshot()===$before&&!$db->inTransaction(),'no entry, credential, refund or checkin mutations');
    echo "BRVTAL attendee read MariaDB PASS.\n";
} finally { $root->exec('DROP DATABASE '.$name); }
