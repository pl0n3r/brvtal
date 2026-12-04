<?php
declare(strict_types=1);
require_once __DIR__.'/../../config/ticketing_admin_courtesy.php';
require_once __DIR__.'/../../config/ticketing_inventory.php';
function courtesyReadAssert(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException('Courtesy read: '.$why);
}
foreach ([['event_id'=>'0'],['ticket_type_id'=>'1 OR 1=1'],['invite_id'=>'-1'],
    ['cursor'=>'01'],['limit'=>'51'],['category'=>'unknown'],['status'=>'paid'],
    ['recipient_digest'=>'x'],['q'=>'guest@example.test'],['event_id'=>['1']],
    ['invite_id'=>'99999999999999999999999999']] as $bad) {
    try { brvtalCourtesyAdminFilters($bad); throw new RuntimeException('invalid accepted'); }
    catch (InvalidArgumentException) {}
}
// Interleave a writer immediately after totals, without timing-dependent sleeps.
class CourtesySnapshotStatement extends PDOStatement {
    protected function __construct(private readonly Closure $afterTotals) {}
    public function execute(?array $params = null): bool {
        $ok = parent::execute($params);
        if (str_contains($this->queryString, 'GROUP BY effective_status')) {
            ($this->afterTotals)();
        }
        return $ok;
    }
}
if (getenv('BRVTAL_INTEGRATION_TESTS') !== '1') {
    echo "Courtesy read filters OK; database fixture skipped.\n"; exit(0);
}
$prefix=(string)getenv('BRVTAL_TEST_DB_NAME');
courtesyReadAssert(preg_match('/^brvtal_test[A-Za-z0-9_]*$/D',$prefix)===1,'disposable namespace');
$name=$prefix.'_courtesy_read_'.bin2hex(random_bytes(4));
$dsn='mysql:host='.(getenv('BRVTAL_TEST_DB_HOST')?:'127.0.0.1')
    .';port='.(getenv('BRVTAL_TEST_DB_PORT')?:3306).';charset=utf8mb4';
$user=(string)(getenv('BRVTAL_TEST_DB_USER')?:'root');
$pass=(string)getenv('BRVTAL_TEST_DB_PASS');
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false];
$root=new PDO($dsn,$user,$pass,$opts);
$root->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4');
try {
    $db=new PDO($dsn.';dbname='.$name,$user,$pass,$opts);
    foreach ([
        'CREATE TABLE events(id INT UNSIGNED PRIMARY KEY,title VARCHAR(180)) ENGINE=InnoDB',
        'CREATE TABLE admins(id INT UNSIGNED PRIMARY KEY,staff_role VARCHAR(32),is_active TINYINT) ENGINE=InnoDB',
        'CREATE TABLE event_ticket_types(id INT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED,name VARCHAR(100),
            UNIQUE KEY type_event(id,event_id)) ENGINE=InnoDB',
        'CREATE TABLE ticket_orders(id BIGINT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED NOT NULL,
            status VARCHAR(24) NOT NULL,buyer_id BIGINT UNSIGNED NULL,
            UNIQUE KEY order_event(id,event_id)) ENGINE=InnoDB',
        'CREATE TABLE ticket_buyers(id BIGINT UNSIGNED PRIMARY KEY,email VARCHAR(190)) ENGINE=InnoDB',
        'CREATE TABLE ticket_order_items(id BIGINT UNSIGNED PRIMARY KEY,order_id BIGINT UNSIGNED,
            event_id INT UNSIGNED,ticket_type_id INT UNSIGNED,quantity INT UNSIGNED) ENGINE=InnoDB',
        "INSERT INTO events VALUES (1,'Evento uno'),(2,'Evento dos'),(3,'Evento tres')",
        "INSERT INTO admins VALUES (7,'superadmin',1),(8,'admin',1),(9,'door',1),(10,'superadmin',0),(11,'owner',1)",
        "INSERT INTO event_ticket_types VALUES (11,1,'General'),(12,1,'VIP'),(21,2,'General'),(31,3,'Invitados')"
    ] as $sql) $db->exec($sql);
    // Real invitation, entry and mail migrations, only synthetic prerequisites.
    foreach (['migration_ticketing_entries_01.sql','migration_ticketing_reservations_01.sql',
        'migration_ticketing_courtesy_01.sql',
        'migration_ticketing_mail_outbox_01.sql','migration_ticketing_mail_history_01.sql'] as $file) {
        $sql=(string)file_get_contents(__DIR__.'/../../database/'.$file);
        $sql=(string)preg_replace('/^\s*--[^\r\n]*$/m','',$sql);
        foreach (array_filter(array_map(trim(...),explode(';',$sql))) as $statement) $db->exec($statement);
    }
    $db->exec('INSERT INTO ticket_inventory_types(ticket_type_id,event_id,capacity,courtesy_capacity)
        VALUES (11,1,20,5),(21,2,20,2),(31,3,20,5)');
    // id,event,type,category,invite state,actual entry state,revision
    $cases=[
        101=>[1,11,'artist','issued','issued',0],
        102=>[1,11,'staff','issued','used',0],
        103=>[1,12,'press','revoked','revoked',0],
        104=>[2,21,'partner','issued','issued',1],
        105=>[2,21,'staff','used','used',0],
        106=>[1,12,'artist','issued','refunded',0],
        107=>[2,21,'artist','issued','issued',0],
        108=>[1,11,'staff','issued','issued',0],
    ];
    $addOrder=$db->prepare("INSERT INTO ticket_orders VALUES (?,?,'paid',?)");
    $addBuyer=$db->prepare('INSERT INTO ticket_buyers VALUES (?,?)');
    $addItem=$db->prepare('INSERT INTO ticket_order_items VALUES (?,?,?,?,1)');
    $addEntry=$db->prepare("INSERT INTO ticket_entries(id,public_id,order_item_id,event_id,ticket_type_id,
        unit_number,status,issued_at_utc) VALUES (?,?,?,?,?,1,?,'2026-11-20')");
    $addInvite=$db->prepare("INSERT INTO ticket_courtesy_invites(id,event_id,ticket_type_id,order_id,
        entry_id,category,recipient_digest,request_digest,reason,authorized_by,status,resend_requests,
        revoked_by,revoked_at_utc) VALUES (?,?,?,?,?,?,?,?,?,7,?,?,?,?)");
    foreach ($cases as $id=>[$event,$type,$cat,$invite,$entry,$revision]) {
        // Broken cross-event linkage must be exposed as unknown, not as a valid used/issued ticket.
        $actualEvent=$id===108?2:$event; $actualType=$id===108?21:$type;
        $addBuyer->execute([$id,'invitado'.$id.'@example.test']);
        $addOrder->execute([$id,$actualEvent,$id]);
        $addItem->execute([$id,$id,$actualEvent,$actualType]);
        $addEntry->execute([$id,str_pad((string)$id,16,'0',STR_PAD_LEFT),$id,$actualEvent,$actualType,$entry]);
        $addInvite->execute([$id,$event,$type,$id,$id,$cat,hash('sha256','recipient'.$id),
            hash('sha256','request'.$id),'Private fixture reason',$invite,$revision,
            $invite==='revoked'?7:null,$invite==='revoked'?'2026-11-21':null]);
    }
    // Deliberately unequal invitation and inventory counts; quantities are authoritative.
    $hold=$db->prepare("INSERT INTO ticket_inventory_holds
        (order_id,event_id,ticket_type_id,quantity,kind,status,expires_at_utc)
        VALUES (?,?,?,?,?,?,'2099-01-01')");
    foreach ([
        [101,1,11,2,'courtesy','consumed'], [102,1,11,1,'courtesy','consumed'],
        [103,1,12,7,'courtesy','released'], [106,1,12,1,'courtesy','consumed'],
        [104,2,21,2,'courtesy','consumed'], [105,2,21,1,'courtesy','consumed'],
        [107,2,21,9,'paid','consumed'], [108,2,21,8,'courtesy','active']
    ] as $record) $hold->execute($record);
    $mail=$db->prepare("INSERT INTO ticket_mail_outbox(id,message_key,payload_hash,related_ref,recipient_email,
        subject,body_text,state,provider_message_id,accepted_at) VALUES (?,?,?,?,'guest@example.test',
        'Private fixture subject','Private fixture bearer BRVTAL:T1:',?,?,?)");
    $history=$db->prepare("INSERT INTO ticket_mail_history(outbox_id,message_key,recipient_hint,recipient_digest,
        resend_email_id,delivery_state,state_at,retention_until) VALUES (?,?, 'g***@example.test',?,?,?,
        '2026-11-22','2027-01-01')");
    foreach ([
        [101,'queued',null,null,'courtesy:101',null],
        [102,'accepted','provider102','2026-11-21','courtesy:102',null],
        [103,'accepted','provider103','2026-11-21','courtesy:103','provider103'],
        [104,'accepted','provider104','2026-11-21','courtesy:104','provider104'],
        [105,'queued',null,null,'courtesy:999',null],
        [106,'accepted',null,null,'courtesy:106',null],
        [107,'accepted','provider107','2026-11-21','courtesy:107','foreign107']
    ] as [$id,$state,$provider,$accepted,$ref,$historyProvider]) {
        $key='courtesy:'.$id.':0';
        $mail->execute([$id,$key,hash('sha256','payload'.$id),$ref,$state,$provider,$accepted]);
        if ($historyProvider !== null) $history->execute([$id,$key,hash('sha256','history'.$id),$historyProvider,'delivered']);
    }
    $snapshot=static function () use ($db): string {
        $rows=[];
        foreach (['ticket_courtesy_invites','ticket_entries','ticket_order_items','ticket_orders',
            'ticket_mail_outbox','ticket_mail_history','admins','ticket_inventory_types','ticket_inventory_holds',
            'ticket_inventory_events','events','event_ticket_types'] as $table) {
            $key=$table==='ticket_inventory_types'?'ticket_type_id':($table==='ticket_inventory_events'?'event_id':'id');
            $rows[$table]=$db->query("SELECT * FROM $table ORDER BY $key")->fetchAll(PDO::FETCH_ASSOC);
        }
        return hash('sha256',serialize($rows));
    };
    $before=$snapshot();
    foreach ([0,8,9,10,99] as $actor) {
        try { brvtalCourtesyAdminRead($db,$actor,[]); throw new RuntimeException('unauthorized read'); }
        catch (DomainException $e) { courtesyReadAssert($e->getMessage()==='FORBIDDEN','RBAC'); }
    }
    $all=brvtalCourtesyAdminRead($db,7,[]);
    courtesyReadAssert($all===brvtalCourtesyAdminRead($db,11,[]),'owner alias');
    courtesyReadAssert(count($all['rows'])===8 && !$all['has_more'] && $all['next_cursor']===null,'all rows');
    $byId=array_column($all['rows'],null,'id');
    courtesyReadAssert($all['totals']===['issued'=>3,'used'=>2,'revoked'=>1,'refunded'=>1,'unknown'=>1],'effective totals');
    courtesyReadAssert($byId[102]['status']==='used' && $byId[102]['invite_status']==='issued'
        && $byId[102]['incident'] && $byId[108]['status']==='unknown' && $byId[108]['incident']
        && !$byId[103]['incident'],'discrepancy and relation');
    courtesyReadAssert(array_column($all['rows'],'mail_state','id')===[
        108=>'unknown',107=>'accepted',106=>'unknown',105=>'unknown',104=>'unknown',
        103=>'delivered',102=>'accepted',101=>'queued'],'only current authenticated mail proof');
    $ids=[]; $cursor=null;
    do {
        $filters=['limit'=>'2']; if ($cursor!==null) $filters['cursor']=(string)$cursor;
        $page=brvtalCourtesyAdminRead($db,7,$filters);
        courtesyReadAssert($page['totals']===$all['totals'],'cursor independent totals');
        courtesyReadAssert($page['catalog']===$all['catalog'],'cursor independent capacity');
        array_push($ids,...array_column($page['rows'],'id')); $cursor=$page['next_cursor'];
    } while ($page['has_more']);
    courtesyReadAssert($ids===[108,107,106,105,104,103,102,101],'stable descending keyset');
    $subset=brvtalCourtesyAdminRead($db,7,['event_id'=>'1','ticket_type_id'=>'11','category'=>'staff','status'=>'used']);
    courtesyReadAssert(array_column($subset['rows'],'id')===[102] && $subset['totals']['used']===1,'combined filters');
    courtesyReadAssert(array_column(brvtalCourtesyAdminRead($db,7,['invite_id'=>'103'])['rows'],'id')===[103]
        && brvtalCourtesyAdminRead($db,7,['invite_id'=>'999'])['rows']===[],'internal reference');
    courtesyReadAssert(array_column($all['catalog'],'ticket_type_id')===[31,21,11,12],'independent real catalog');
    $catalog=array_column($all['catalog'],null,'ticket_type_id');
    $capacity=static fn(array $item):array=>[$item['courtesy_capacity'],$item['courtesy_consumed'],
        $item['courtesy_remaining'],$item['courtesy_capacity_state']];
    courtesyReadAssert($capacity($catalog[11])===[5,3,2,'known'],'sum units, not invitations');
    courtesyReadAssert($capacity($catalog[21])===[2,3,-1,'overconsumed'],'overconsumption visible');
    courtesyReadAssert($capacity($catalog[31])===[5,0,5,'known'],'configured empty type');
    courtesyReadAssert($capacity($catalog[12])===[null,1,null,'unknown'],'historical unconfigured type');
    foreach ($all['catalog'] as $item) {
        $canonical=brvtal_ticket_inventory_usage($db,$item['event_id'],$item['ticket_type_id'],'2026-11-22');
        courtesyReadAssert($item['courtesy_consumed']===$canonical['courtesy'],'canonical T05 parity per type');
        courtesyReadAssert(array_keys($item)===['event_id','event_title','ticket_type_id','ticket_type_name',
            'courtesy_capacity','courtesy_consumed','courtesy_remaining','courtesy_capacity_state'],
            'exact catalog projection');
    }
    courtesyReadAssert($subset['catalog']===$all['catalog'],'filters do not change capacity');
    courtesyReadAssert(array_sum(array_column($all['catalog'],'courtesy_consumed'))===
        brvtal_ticket_inventory_usage($db,1,0,'2026-11-22')['courtesy']+
        brvtal_ticket_inventory_usage($db,2,0,'2026-11-22')['courtesy']+
        brvtal_ticket_inventory_usage($db,3,0,'2026-11-22')['courtesy'],'no double count across types');
    $allowed=['id','event_id','event_title','ticket_type_id','ticket_type_name','category','created_at_utc',
        'invite_status','status','resend_requests','mail_state','recipient_email','incident'];
    foreach ($all['rows'] as $row) courtesyReadAssert(array_keys($row)===$allowed,'exact projection');
    foreach ($all['rows'] as $row)
        courtesyReadAssert($row['recipient_email']===($row['id']===108?null:'invitado'.$row['id'].'@example.test'),
            'own guest email, none for incoherent linkage');
    courtesyReadAssert(brvtalCourtesyAdminRead($db,7,['invite_id'=>'108'])['rows'][0]['recipient_email']===null,
        'detail fails closed');
    $json=json_encode($all,JSON_THROW_ON_ERROR);
    foreach (['guest@example.test','recipient_digest','request_digest','BRVTAL:T1:','Private fixture',
        'provider103','public_id','recipient_hint'] as $secret)
        courtesyReadAssert(!str_contains($json,$secret),'no secrets or PII');
    courtesyReadAssert($before===$snapshot(),'read-only database snapshot');
    $reader=new PDO($dsn.';dbname='.$name,$user,$pass,$opts);
    $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $reader->setAttribute(PDO::ATTR_STATEMENT_CLASS,[CourtesySnapshotStatement::class,
        [static function () use ($db,$reader): void {
            courtesyReadAssert($reader->inTransaction(),'owned transaction active');
            $db->beginTransaction();
            $db->exec("UPDATE ticket_entries SET status='used' WHERE id=101");
            $db->exec('UPDATE ticket_inventory_types SET courtesy_capacity=6 WHERE ticket_type_id=11');
            $db->exec('UPDATE ticket_inventory_holds SET quantity=3 WHERE order_id=101');
            $db->commit();
        }]]);
    $consistent=brvtalCourtesyAdminRead($reader,7,[]);
    courtesyReadAssert($consistent===$all && !$reader->inTransaction(),'concurrent snapshot consistency');
    $fresh=brvtalCourtesyAdminRead($db,7,[]);
    courtesyReadAssert($fresh['totals']['used']===3,'writer committed');
    courtesyReadAssert($capacity(array_column($fresh['catalog'],null,'ticket_type_id')[11])===[6,4,2,'known'],
        'fresh snapshot observes both allocation and consumption');
    $db->exec("UPDATE ticket_entries SET status='issued' WHERE id=101");
    $db->exec('UPDATE ticket_inventory_types SET courtesy_capacity=5 WHERE ticket_type_id=11');
    $db->exec('UPDATE ticket_inventory_holds SET quantity=2 WHERE order_id=101');
    $db->beginTransaction();
    courtesyReadAssert(brvtalCourtesyAdminRead($db,7,[])===$all && $db->inTransaction(),'caller owns transaction');
    $db->rollBack();
    $reader->setAttribute(PDO::ATTR_STATEMENT_CLASS,[CourtesySnapshotStatement::class,[static function (): void {
        throw new RuntimeException('snapshot test failure');
    }]]);
    try { brvtalCourtesyAdminRead($reader,7,[]); throw new RuntimeException('failure not raised'); }
    catch (RuntimeException $e) {
        courtesyReadAssert($e->getMessage()==='snapshot test failure' && !$reader->inTransaction(),'owned rollback');
    }
    unset($reader);
    courtesyReadAssert($before===$snapshot(),'snapshot fixture restored');
    $db->exec('DROP TABLE ticket_inventory_types');
    $unconfigured=brvtalCourtesyAdminRead($db,7,[]);
    courtesyReadAssert(array_column($unconfigured['catalog'],'ticket_type_id')===[21,11,12],
        'missing config preserves historical catalog');
    foreach ($unconfigured['catalog'] as $item) {
        courtesyReadAssert($capacity($item)===[null,$catalog[$item['ticket_type_id']]['courtesy_consumed'],null,'unknown'],
            'missing configuration never invents allocation');
    }
    $db->exec('CREATE TABLE ticket_inventory_types(ticket_type_id INT PRIMARY KEY,event_id INT,courtesy_capacity INT)');
    $db->exec('INSERT INTO ticket_inventory_types VALUES (11,1,5),(31,3,5)');
    $partial=array_column(brvtalCourtesyAdminRead($db,7,[])['catalog'],null,'ticket_type_id');
    courtesyReadAssert($capacity($partial[31])===[null,0,null,'unknown'],'partial schema preserves configured type');
    $db->exec('ALTER TABLE ticket_inventory_types ADD capacity INT');
    $db->exec('UPDATE ticket_inventory_types SET capacity=2 WHERE ticket_type_id=11');
    $inconsistent=array_column(brvtalCourtesyAdminRead($db,7,[])['catalog'],null,'ticket_type_id');
    courtesyReadAssert($capacity($inconsistent[11])===[null,3,null,'unknown'],'invalid allocation fails closed');
    $db->exec('UPDATE ticket_inventory_types SET capacity=20');
    $db->exec('DROP TABLE ticket_inventory_holds');
    $noHolds=array_column(brvtalCourtesyAdminRead($db,7,[])['catalog'],null,'ticket_type_id');
    courtesyReadAssert($capacity($noHolds[11])===[5,null,null,'unknown'],'absent holds are not zero');
    courtesyReadAssert($capacity($noHolds[31])===[5,null,null,'unknown'],'empty type with missing evidence');
    $db->exec('CREATE TABLE ticket_inventory_holds(ticket_type_id INT,event_id INT,quantity INT,kind VARCHAR(20))');
    $partialHolds=array_column(brvtalCourtesyAdminRead($db,7,[])['catalog'],null,'ticket_type_id');
    courtesyReadAssert($capacity($partialHolds[11])===[5,null,null,'unknown'],'partial holds schema');
    $db->exec('ALTER TABLE ticket_inventory_holds ADD status VARCHAR(20)');
    $db->exec("INSERT INTO ticket_inventory_holds VALUES (11,2,3,'courtesy','consumed')");
    $mismatch=array_column(brvtalCourtesyAdminRead($db,7,[])['catalog'],null,'ticket_type_id');
    courtesyReadAssert($capacity($mismatch[11])===[5,null,null,'unknown'],'inconsistent event proof');
    $db->exec('DROP TABLE ticket_mail_history');
    courtesyReadAssert(brvtalCourtesyAdminRead($db,7,['invite_id'=>'103'])['rows'][0]['mail_state']==='accepted',
        'missing history does not invent delivery');
    $db->exec('DROP TABLE ticket_mail_outbox');
    courtesyReadAssert(brvtalCourtesyAdminRead($db,7,['invite_id'=>'103'])['rows'][0]['mail_state']==='unknown',
        'missing outbox is unknown');
} finally {
    $root->exec('DROP DATABASE IF EXISTS '.$name);
}
echo "BRVTAL courtesy admin read MariaDB PASS.\n";
