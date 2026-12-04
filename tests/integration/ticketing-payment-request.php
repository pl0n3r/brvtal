<?php
declare(strict_types=1);

// @brvtal-ci database
require_once __DIR__ . '/../../config/ticketing_payment_request.php';

function requestAssert(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException('PAYMENT_REQUEST: ' . $message);
    }
}
function requestReject(callable $call, string $reason): void
{
    try {
        $call();
    } catch (DomainException | InvalidArgumentException $error) {
        requestAssert($error->getMessage() === $reason, 'unexpected rejection');
        return;
    }
    throw new RuntimeException('PAYMENT_REQUEST: accepted invalid request');
}
if (getenv('BRVTAL_INTEGRATION_TESTS') !== '1') {
    exit(0);
}
$base = (string)getenv('BRVTAL_TEST_DB_NAME');
requestAssert(preg_match('/^brvtal_test[A-Za-z0-9_]*$/D',$base) === 1, 'disposable database');
$host = (string)getenv('BRVTAL_TEST_DB_HOST');
requestAssert($host === '127.0.0.1','local fixture only');
$port = (int)(getenv('BRVTAL_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('BRVTAL_TEST_DB_USER') ?: 'root');
$pass = (string)(getenv('BRVTAL_TEST_DB_PASS') ?: '');
$opt = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,$opt);
$name = $base . '_payreq_' . bin2hex(random_bytes(3));
$server->exec("CREATE DATABASE $name");
register_shutdown_function(static function () use ($server,$name): void {
    $server->exec("DROP DATABASE IF EXISTS $name");
});
$db = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",$user,$pass,$opt);
foreach ([
    "CREATE TABLE admins (id INT UNSIGNED PRIMARY KEY,is_active INT,staff_role VARCHAR(32))",
    "CREATE TABLE events (id INT UNSIGNED PRIMARY KEY,status VARCHAR(32),event_date DATETIME,
        published_at DATETIME,max_per_buyer INT UNSIGNED NULL)",
    "CREATE TABLE event_ticket_types (id INT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED,name VARCHAR(120),
        price DECIMAL(12,2),door_price_cop INT UNSIGNED NULL,status VARCHAR(32),currency VARCHAR(3),
        available_from DATETIME,available_until DATETIME,min_per_order INT UNSIGNED NULL,max_per_order INT UNSIGNED NULL)",
] as $ddl) {
    $db->exec($ddl);
}
// Apply the real existing order, inventory and audit schema, not new DDL.
foreach (['orders','reservations','order_notes','stages','entries'] as $migration) {
    $sql = file_get_contents(__DIR__ . '/../../database/migration_ticketing_' . $migration . '_01.sql');
    requestAssert(is_string($sql),'canonical migration readable');
    // Avoid pending result sets from multi-statement SQL with native prepares.
    $sql = preg_replace('/^\s*--[^\n]*$/m','',$sql);
    foreach (array_filter(array_map(trim(...),explode(';',(string)$sql))) as $statement) {
        $db->exec($statement);
    }
}
$db->exec("CREATE TABLE ticket_issue_outbox (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,order_id BIGINT UNSIGNED)");
$db->exec("INSERT INTO admins VALUES (1,1,'superadmin'),(2,1,'admin'),(3,0,'superadmin'),(4,1,'superadmin')");
$db->exec("INSERT INTO ticket_buyers(id,public_id,email,status) VALUES
    (1,UNHEX(REPEAT('ab',16)),'fixture@example.test','guest'),(2,UNHEX(REPEAT('cd',16)),'second@example.test','guest')");
$clock = new DateTimeImmutable('now',new DateTimeZone('America/Bogota'));
$db->prepare("INSERT INTO events VALUES (1,'published',?,?,2),(2,'published',?,?,NULL)")
    ->execute([$clock->modify('+5 days')->format('Y-m-d H:i:s'),$clock->modify('-1 day')->format('Y-m-d H:i:s'),
        $clock->modify('+5 days')->format('Y-m-d H:i:s'),$clock->modify('-1 day')->format('Y-m-d H:i:s')]);
$db->exec("INSERT INTO event_ticket_types VALUES
    (10,1,'Synthetic',25000,90000,'active','COP',NULL,NULL,1,2),
    (20,2,'Synthetic other',25000,NULL,'active','COP',NULL,NULL,NULL,NULL)");
$db->exec("INSERT INTO ticket_inventory_events VALUES (1,2),(2,2)");
$db->exec("INSERT INTO ticket_inventory_types VALUES (10,1,2,0),(20,2,2,0)");
$db->prepare("INSERT INTO ticket_type_stages(event_id,ticket_type_id,code,price_cop,cumulative_capacity,opens_at_local,closes_at_local)
    VALUES (1,10,'preventa',30000,2,?,?)")->execute([
        $clock->modify('-1 day')->format('Y-m-d H:i:s'),$clock->modify('+1 day')->format('Y-m-d H:i:s')]);
$input = ['buyer_id'=>1,'event_id'=>1,'ticket_type_id'=>10,'quantity'=>2,'idempotency_key'=>str_repeat('a',32)];
requestReject(fn()=>brvtalPaymentRequestCreate($db,1,$input),'PAYMENT_REQUEST_FORBIDDEN');
requestReject(fn()=>brvtalPaymentRequestCreate($db,2,$input,true),'PAYMENT_REQUEST_FORBIDDEN');
requestReject(fn()=>brvtalPaymentRequestCreate($db,3,$input,true),'PAYMENT_REQUEST_FORBIDDEN');
requestReject(fn()=>brvtalPaymentRequestCreate($db,1,$input+['total_cop'=>1],true),'PAYMENT_REQUEST_INVALID');
requestReject(fn()=>brvtalPaymentRequestCreate($db,1,array_replace($input,['quantity'=>3]),true),'PURCHASE_LIMIT');
$first = brvtalPaymentRequestCreate($db,1,$input,true);
$id = $first['order_id'];
requestAssert($first['status']==='pending' && $first['amount_cop']===60000 && !$first['replayed'],'web stage snapshot');
$db->exec("UPDATE ticket_type_stages SET price_cop=35000 WHERE ticket_type_id=10");
$again = brvtalPaymentRequestCreate($db,1,$input,true);
requestAssert($again['replayed'] && $again['order_id']===$id && $again['amount_cop']===60000,'same intent no repricing');
requestReject(fn()=>brvtalPaymentRequestCreate($db,1,array_replace($input,['quantity'=>1]),true),'PAYMENT_REQUEST_CONFLICT');
requestReject(fn()=>brvtalPaymentRequestCreate($db,1,array_replace($input,['event_id'=>2,'ticket_type_id'=>20]),true),'PAYMENT_REQUEST_CONFLICT');
$second = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",$user,$pass,$opt);
$other = array_replace($input,['buyer_id'=>2,'idempotency_key'=>str_repeat('b',32)]);
requestReject(fn()=>brvtalPaymentRequestCreate($second,4,$other,true),'INVENTORY_SOLD_OUT');
requestAssert((int)$db->query('SELECT COUNT(*) FROM ticket_orders')->fetchColumn()===1,'one order only');
requestAssert((int)$db->query('SELECT COUNT(*) FROM ticket_order_notes WHERE actor_admin_id=1')->fetchColumn()===1,'actor audit');
requestAssert((int)$db->query('SELECT COUNT(*) FROM ticket_payment_attempts')->fetchColumn()===0,'no attempt');
requestAssert((int)$db->query('SELECT COUNT(*) FROM ticket_issue_outbox')->fetchColumn()===0,'no issuance');
$hold = $db->query("SELECT status,expires_at_utc FROM ticket_inventory_holds WHERE order_id=$id")->fetch(PDO::FETCH_ASSOC);
requestAssert($hold['status']==='active' && $hold['expires_at_utc']===$first['expires_at_utc'],'shared expiry');
$migration = 'migration_zz_ticketing_payment_request_01.sql';
$directory = __DIR__ . '/../../database/';
$intent = $input['idempotency_key'];
$expiry = strtotime($first['expires_at_utc'] . ' UTC');
$issue = fn()=>brvtalPaymentRequestCapabilityIssue($db,1,1,$id,$intent,true);
requestReject($issue,'PAYMENT_CAPABILITY_UNAVAILABLE');
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,str_repeat('a',64),$id,'pay_order',time()),'absent schema denies');
brvtal_migration_apply_file($db,$directory . 'migration_schema_migrations_01.sql','ci');
brvtal_migration_apply_file($db,$directory . $migration,'ci');
requestReject(fn()=>brvtalPaymentRequestCapabilityIssue($db,4,1,$id,$intent,true),'PAYMENT_REQUEST_UNAVAILABLE');
requestReject(fn()=>brvtalPaymentRequestCapabilityIssue($db,1,1,$id,str_repeat('z',32),true),'PAYMENT_REQUEST_UNAVAILABLE');
requestReject(fn()=>brvtalPaymentRequestCapabilityIssue($db,1,1,$id,$intent),'PAYMENT_REQUEST_FORBIDDEN');
$token = $issue();
$row = $db->query('SELECT * FROM ticket_payment_request_capabilities')->fetch(PDO::FETCH_ASSOC);
requestAssert(preg_match('/^[a-f0-9]{64}$/D',$token)===1
    && $row['token_hash']===brvtalPaymentRequestCapabilityHash($token)
    && !str_contains(json_encode($row,JSON_THROW_ON_ERROR),$token)
    && (int)$row['order_id']===$id && (int)$row['actor_admin_id']===1
    && $row['expires_at_utc']===$first['expires_at_utc'],'durable hash, provenance and bounded expiry');
requestReject($issue,'PAYMENT_CAPABILITY_ALREADY_ISSUED');
$statusToken = strtolower((string)$db->query("SELECT HEX(public_id) FROM ticket_orders WHERE id=$id")->fetchColumn());
requestAssert(brvtalPaymentRequestCapabilityMatches($second,$token,$id,'pay_order',$expiry-1),'durable across connections');
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,$statusToken,$id,'pay_order',$expiry-1),'status token is not payment authority');
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,str_repeat('c',64),$id,'pay_order',$expiry-1),'foreign token');
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,$token,$id+1,'pay_order',$expiry-1),'other order denied');
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,$token,$id,'account',$expiry-1),'account denied');
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,$token,$id,'pay_order',$expiry+1),'expiry boundary');
putenv('BRVTAL_INTEGRATION_TESTS=0');
try {
    requestAssert(!brvtalPaymentRequestCapabilityMatches($db,$token,$id,'pay_order',time()),'guard off denies');
    requestReject($issue,'PAYMENT_REQUEST_FORBIDDEN');
    requestReject(fn()=>brvtalPaymentRequestCapabilityRevoke($db,1,1,$id,$intent,true),'PAYMENT_REQUEST_FORBIDDEN');
} finally {
    putenv('BRVTAL_INTEGRATION_TESTS=1');
}
$db->exec('ALTER TABLE ticket_payment_request_capabilities DROP CONSTRAINT ck_payment_request_actor');
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,$token,$id,'pay_order',time()),'partial schema denies');
requestReject($issue,'PAYMENT_CAPABILITY_UNAVAILABLE');
$db->exec('ALTER TABLE ticket_payment_request_capabilities ADD CONSTRAINT ck_payment_request_actor CHECK (actor_admin_id > 0)');
requestReject(fn()=>brvtalPaymentRequestCapabilityRevoke($db,4,1,$id,$intent,true),'PAYMENT_REQUEST_UNAVAILABLE');
brvtalPaymentRequestCapabilityRevoke($db,1,1,$id,$intent,true);
$revoked = $db->query('SELECT revoked_at_utc FROM ticket_payment_request_capabilities')->fetchColumn();
brvtalPaymentRequestCapabilityRevoke($db,1,1,$id,$intent,true);
requestAssert(is_string($revoked) && $revoked===$db->query('SELECT revoked_at_utc FROM ticket_payment_request_capabilities')->fetchColumn(),
    'idempotent revoke');
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,$token,$id,'pay_order',time()),'revoked denies');
requestReject($issue,'PAYMENT_CAPABILITY_ALREADY_ISSUED');
$db->prepare("INSERT INTO ticket_payment_attempts(order_id,provider,provider_reference,idempotency_key_hash,status,gross_amount_cop)
    VALUES (?,'fixture','late-fixture',?,'pending',60000)")->execute([$id,str_repeat('f',64)]);
requestReject(fn()=>brvtalPaymentRequestCancel($db,1,1,$id,$input['idempotency_key'],true),'PAYMENT_RECONCILIATION_REQUIRED');
requestAssert($db->query("SELECT status FROM ticket_inventory_holds WHERE order_id=$id")->fetchColumn()==='active','uncertain hold not released');
requestAssert($db->query("SELECT status FROM ticket_orders WHERE id=$id")->fetchColumn()==='pending','late payment remains reconcilable');
$db->exec("UPDATE ticket_payment_attempts SET status='error' WHERE order_id=$id");
requestReject(fn()=>brvtalPaymentRequestCancel($db,1,1,$id,$input['idempotency_key'],true),'PAYMENT_RECONCILIATION_REQUIRED');
$db->exec("UPDATE ticket_payment_attempts SET status='declined' WHERE order_id=$id");
requestReject(fn()=>brvtalPaymentRequestCancel($db,1,1,$id,str_repeat('z',32),true),'PAYMENT_REQUEST_UNAVAILABLE');
requestReject(fn()=>brvtalPaymentRequestCancel($db,4,1,$id,$input['idempotency_key'],true),'PAYMENT_REQUEST_UNAVAILABLE');
brvtalPaymentRequestCancel($db,1,1,$id,$input['idempotency_key'],true);
requestAssert($db->query("SELECT status FROM ticket_inventory_holds WHERE order_id=$id")->fetchColumn()==='released','safe release');
requestAssert(brvtalPaymentRequestCreate($db,1,$input,true)['status']==='cancelled','cancelled replay never creates order');
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,$token,$id,'pay_order',$expiry-1),'cancelled order denies capability');
$request = brvtalPaymentRequestCreate($second,4,$other,true);
requestAssert($request['amount_cop']===70000 && $request['order_id']!==$id,'released stock and current quote');
requestAssert((int)$db->query("SELECT COUNT(*) FROM ticket_orders WHERE status='paid'")->fetchColumn()===0,'no paid orders');
requestAssert((int)$db->query("SELECT COUNT(*) FROM ticket_payment_attempts WHERE status='approved'")->fetchColumn()===0,'no revenue');
requestAssert((int)$db->query('SELECT COUNT(*) FROM ticket_issue_outbox')->fetchColumn()===0,'no QR issuance job');
requestAssert((int)$db->query('SELECT COUNT(*) FROM ticket_entries')->fetchColumn()===0,'no QR entries');
$nextId = $request['order_id'];
requestReject($issue,'PAYMENT_REQUEST_UNAVAILABLE');
$nextToken = brvtalPaymentRequestCapabilityIssue($second,4,1,$nextId,$other['idempotency_key'],true);
requestAssert(brvtalPaymentRequestCapabilityMatches($db,$nextToken,$nextId,'pay_order',time()),'second order eligible');
$db->prepare("UPDATE ticket_inventory_holds SET expires_at_utc=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE order_id=?")->execute([$nextId]);
requestAssert(!brvtalPaymentRequestCapabilityMatches($db,$nextToken,$nextId,'pay_order',time()),'expired hold denies capability even before link expiry');
// Competing independent actors against the last two units under the Event mutex.
$worker = <<<'PHP'
require $argv[1];
$db = new PDO('mysql:host=127.0.0.1;port=' . (getenv('BRVTAL_TEST_DB_PORT') ?: 3306) . ';dbname=' . $argv[2] . ';charset=utf8mb4',
    (string)(getenv('BRVTAL_TEST_DB_USER') ?: 'root'),(string)(getenv('BRVTAL_TEST_DB_PASS') ?: ''),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
echo "ready\n";
fflush(STDOUT);
try {
    brvtalPaymentRequestCreate($db,(int)$argv[3],['buyer_id'=>(int)$argv[4],'event_id'=>2,
        'ticket_type_id'=>20,'quantity'=>2,'idempotency_key'=>str_repeat($argv[5],32)],true);
    echo "ok\n";
} catch (DomainException $error) {
    echo $error->getMessage() . "\n";
}
PHP;
$workers = [];
$db->beginTransaction();
try {
    $db->query('SELECT id FROM events WHERE id=2 FOR UPDATE')->fetchColumn();
    foreach ([[1,1,'c'],[4,2,'d']] as [$actor,$buyer,$key]) {
        $proc = proc_open([PHP_BINARY,'-r',$worker,__DIR__.'/../../config/ticketing_payment_request.php',
            $name,(string)$actor,(string)$buyer,$key],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        requestAssert(is_resource($proc),'worker started');
        fclose($pipes[0]);
        $workers[] = [$proc,$pipes[1],$pipes[2]];
    }
    foreach ($workers as [, $stdout]) {
        stream_set_timeout($stdout,10);
        requestAssert(trim((string)fgets($stdout))==='ready','worker barrier');
    }
} finally {
    $db->rollBack();
}
$outcomes = [];
foreach ($workers as [$proc,$stdout,$stderr]) {
    $outcomes[] = trim((string)stream_get_contents($stdout));
    $error = trim((string)stream_get_contents($stderr));
    fclose($stdout);
    fclose($stderr);
    requestAssert(proc_close($proc)===0 && $error==='','worker completed');
}
sort($outcomes);
requestAssert($outcomes===['INVENTORY_SOLD_OUT','ok'],'one winner for final stock');
requestAssert((int)$db->query('SELECT COUNT(*) FROM ticket_orders WHERE event_id=2')->fetchColumn()===1,'no extra order');
echo "BRVTAL_MARKED_DATABASE_PASS: ticketing-payment-request.php\n";
