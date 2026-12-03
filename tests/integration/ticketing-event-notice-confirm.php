<?php
declare(strict_types=1);
// @brvtal-ci database
require_once __DIR__.'/../../config/ticketing_event_notice_confirm.php';
function confirmCheck(bool $ok,string $why): void {if (!$ok) throw new RuntimeException('T2093: '.$why);}
function confirmReject(callable $call,string $why,string $code='NOTICE_CONFLICT'): void {
    try {$call();} catch (DomainException $e) {confirmCheck($e->getMessage()===$code,$why);return;}
    throw new RuntimeException('T2093 accepted: '.$why);
}
$prefix=(string)getenv('BRVTAL_TEST_DB_NAME');
confirmCheck(getenv('BRVTAL_INTEGRATION_TESTS')==='1'&&getenv('BRVTAL_TEST_DB_HOST')==='127.0.0.1'
    && preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D',$prefix)&&strlen($prefix)<=40,'isolated loopback required');
$port=(int)(getenv('BRVTAL_TEST_DB_PORT')?:3306);$user=(string)getenv('BRVTAL_TEST_DB_USER');$pass=(string)getenv('BRVTAL_TEST_DB_PASS');
$dsn="mysql:host=127.0.0.1;port=$port;charset=utf8mb4";$name=$prefix.'_confirm_'.bin2hex(random_bytes(4));
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO($dsn,$user,$pass,$opts);$server->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4');
$root=sys_get_temp_dir().'/brvtal-notice-'.bin2hex(random_bytes(8));$proc=null;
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
    $db->exec("INSERT INTO admins VALUES(1,'superadmin',1,1),(2,'owner',1,1)");
    for($id=1;$id<=3;$id++){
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
    $version->execute([1,1,json_encode($copy,JSON_THROW_ON_ERROR)]);$version->execute([2,2,json_encode($copy,JSON_THROW_ON_ERROR)]);
    $mutate=static fn(array $cmd)=>brvtalNoticeMutate($db,1,1,$cmd);
    $command=static fn(string $action,int $event,int $revision,?string $hmac=null)=>['action'=>$action,'event_id'=>$event,'revision'=>$revision]+($hmac===null?[]:['audience_hmac'=>$hmac]);
    $rows=static fn()=> (int)$db->query('SELECT COUNT(*) FROM ticket_event_notice_recipients')->fetchColumn();
    $draft=$mutate($command('draft',1,0));$confirm=$command('confirm',1,1,$draft['audience_hmac']);
    confirmCheck($draft['state']==='draft'&&$rows()===0&&!str_contains(json_encode($draft),'@'),'draft without PII or intent');
    $db->exec("UPDATE ticket_buyers SET email='changed@example.test' WHERE id=1");
    confirmReject(static fn()=>$mutate($confirm),'audience changed');$db->exec("UPDATE ticket_buyers SET email='fixture1@example.test' WHERE id=1");
    $db->exec("UPDATE events SET title='Changed' WHERE id=1");confirmReject(static fn()=>$mutate($confirm),'event changed');
    $db->exec("UPDATE events SET title='Fixture 1' WHERE id=1");
    $db->exec('UPDATE mail_template_registry SET published_version_id=2 WHERE id=1');confirmReject(static fn()=>$mutate($confirm),'template changed');
    $db->exec('UPDATE mail_template_registry SET published_version_id=1 WHERE id=1');
    $db->exec("UPDATE admins SET staff_role='door' WHERE id=1");confirmReject(static fn()=>$mutate($confirm),'role revoked','FORBIDDEN');
    $db->exec("UPDATE admins SET staff_role='superadmin' WHERE id=1");
    $db->exec("UPDATE admins SET staff_role='owner' WHERE id=1");confirmReject(static fn()=>$mutate($confirm),'authorized role changed');
    $db->exec("UPDATE admins SET staff_role='superadmin' WHERE id=1");
    confirmReject(static fn()=>$mutate($command('confirm',2,1,$draft['audience_hmac'])),'cross-event incident');
    $replacement=$mutate($command('draft',1,1));confirmReject(static fn()=>$mutate($confirm),'superseded revision');
    $confirm=$command('confirm',1,2,$replacement['audience_hmac']);
    $other->exec('SET SESSION innodb_lock_wait_timeout=1');$db->beginTransaction();$db->query('SELECT id FROM events WHERE id=1 FOR UPDATE');
    try {brvtalNoticeMutate($other,1,1,$confirm);throw new RuntimeException('lock bypass');}
    catch(PDOException $e){confirmCheck((int)$e->errorInfo[1]===1205&&!$other->inTransaction(),'concurrent writer fails closed');}
    finally {$db->rollBack();}
    $db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');$db->beginTransaction();
    confirmCheck(brvtalNoticeSnapshot($db,1,'superadmin')['preview']['state']==='known','locked audience');
    try {$other->exec("UPDATE ticket_buyers SET email='racing@example.test' WHERE id=1");throw new RuntimeException('audience lock bypass');}
    catch(PDOException $e){confirmCheck((int)$e->errorInfo[1]===1205,'audience writer blocked during snapshot');}
    finally {$db->rollBack();}
    $db->exec("CREATE TRIGGER reject_intent BEFORE INSERT ON ticket_event_notice_recipients FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    try {$mutate($confirm);throw new RuntimeException('partial confirmation');}catch(PDOException $e){confirmCheck((int)$e->errorInfo[1]===1644,'recipient write failed');}
    $db->exec('DROP TRIGGER reject_intent');
    confirmCheck($rows()===0&&(int)$db->query('SELECT SUM(confirmed) FROM ticket_event_notice_revisions')->fetchColumn()===0,'no partial intents or confirmation');
    $result=$mutate($confirm);confirmCheck($result===$mutate($confirm)&&$result['state']==='confirmed'&&$rows()===1,'confirmation replay');
    $persisted=$db->query('SELECT buyer_id,witness_order_id,intent_state,outbox_id,LENGTH(recipient_hmac) AS digest FROM ticket_event_notice_recipients')->fetch();
    confirmCheck((int)$persisted['buyer_id']===1&&(int)$persisted['witness_order_id']===1&&$persisted['intent_state']==='pending'
        &&$persisted['outbox_id']===null&&(int)$persisted['digest']===32,'exact witness and hash-only intent');
    $d2=$mutate($command('draft',2,0));$cancel=$command('cancel',2,1,$d2['audience_hmac']);
    confirmCheck($mutate($cancel)===$mutate($cancel),'cancellation replay');
    confirmReject(static fn()=>$mutate($command('confirm',2,1,$d2['audience_hmac'])),'cancelled cannot confirm');
    confirmReject(static fn()=>$mutate($command('cancel',1,2,$replacement['audience_hmac'])),'confirmed cancellation belongs to fencing');
    for($id=1000;$id<=1200;$id++)$db->exec("INSERT INTO ticket_orders VALUES($id,3,3,'pending','COP',100)");
    confirmReject(static fn()=>$mutate($command('draft',3,0)),'audience cap');
    confirmCheck((int)$db->query('SELECT COUNT(*) FROM ticket_event_notices WHERE event_id=3')->fetchColumn()===0,'over-cap rollback');
    // Actual HTTP boundary in a disposable webroot; router simulates HTTPS termination and synthetic login.
    mkdir($root,0700);foreach(['config','api','api/ticketing','templates','templates/ticketing','sessions'] as $dir)mkdir($root.'/'.$dir,0700);
    foreach(glob(__DIR__.'/../../config/*.php') as $file)if(basename($file)!=='config.php')copy($file,$root.'/config/'.basename($file));
    foreach(['templates/ticketing/transactional.php','api/ticketing/admin-event-notices.php'] as $file)copy(__DIR__.'/../../'.$file,$root.'/'.$file);
    file_put_contents($root.'/config/config.php','<?php return '.var_export(['db'=>['host'=>'127.0.0.1','port'=>$port,'name'=>$name,'user'=>$user,'pass'=>$pass]],true).';');
    file_put_contents($root.'/router.php','<?php session_save_path(__DIR__."/sessions"); $_SERVER["HTTPS"]=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH)==="/insecure"?"off":"on"; if(str_starts_with($_SERVER["REQUEST_URI"],"/guard-off?"))putenv("BRVTAL_EVENT_NOTICE_FIXTURE_POLICY=disabled"); if($_SERVER["REQUEST_URI"]==="/fixture-login"){require __DIR__."/config/admin_auth.php";brvtal_admin_login_session(1);json_response(["csrf"=>brvtal_admin_csrf_token()]);}require __DIR__."/api/ticketing/admin-event-notices.php";');
    $socket=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($socket,false);fclose($socket);
    $env=['BRVTAL_INTEGRATION_TESTS'=>'1','BRVTAL_TEST_DB_HOST'=>'127.0.0.1','BRVTAL_EVENT_NOTICE_FIXTURE_POLICY'=>'fixture-v1','BRVTAL_EVENT_NOTICE_FIXTURE_HMAC_KEY'=>$key];
    $proc=proc_open([PHP_BINARY,'-d','sendmail_path=/bin/false','-S',$address,$root.'/router.php'],[0=>['pipe','r'],1=>['file',$root.'/http.log','a'],2=>['file',$root.'/http.log','a']],$pipes,$root,$env);
    confirmCheck(is_resource($proc),'HTTP fixture');fclose($pipes[0]);
    for($i=0;$i<50;$i++){if($probe=@stream_socket_client('tcp://'.$address,$eno,$err,0.2)){fclose($probe);break;}usleep(100000);}
    confirmCheck($i<50,'HTTP ready');
    $http=static function(string $path,int $status,array $cmd=[],string $headers='',string $method='POST')use($address):array{
        $body=file_get_contents('http://'.$address.$path,false,stream_context_create(['http'=>['method'=>$method,'header'=>"Content-Type: application/json\r\n".$headers,'content'=>$method==='GET'?'':json_encode($cmd),'ignore_errors'=>true,'timeout'=>10]]));
        $response=http_get_last_response_headers();confirmCheck(preg_match('/^HTTP\/\S+ '.$status.' /',$response[0]??'')===1,'HTTP '.$status.' '.($response[0]??'missing'));
        return [json_decode((string)$body,true,flags:JSON_THROW_ON_ERROR),$response];
    };
    $http('/insecure',403);$http('/notice',401);[$login,$headers]=$http('/fixture-login',200);
    preg_match('/^Set-Cookie: (BRVTAL_ADMIN=[^;]+)/mi',implode("\n",$headers),$cookie);confirmCheck(isset($cookie[1]),'fixture cookie');
    $session='Cookie: '.$cookie[1]."\r\n";$auth=$session.'X-CSRF-Token: '.$login['csrf']."\r\n";
    $http('/notice',419,$command('draft',2,1),$session);$http('/notice',422,$command('draft',2,1)+['recipient'=>'fixture@example.test'],$auth);
    $db->exec("UPDATE admins SET staff_role='door' WHERE id=1");$http('/notice',403,$command('draft',2,1),$auth);
    $db->exec("UPDATE admins SET staff_role='superadmin' WHERE id=1");
    // #2461: recover actual state via GET, without writes or exposing witnesses.
    $db->exec("INSERT INTO events VALUES(4,'Empty fixture','2026-12-30','Fixture','Fixture','Fixture','published','public','2026-12-01'),
        (5,'No incident','2026-12-30','Fixture','Fixture','Fixture','published','public','2026-12-01')");
    $db->exec("INSERT INTO ticket_refund_event_decisions VALUES(4,'cancelled',1,'2026-12-01')");
    $get=static fn(string $path,int $status=200,string $headers='')=>$http($path,$status,[],$headers,'GET')[0];
    $editor=static fn(int $event)=>$get('/notice?operation=editor&event_id='.$event,200,$session)['data'];
    $ledger=static function () use ($db): string {
        $data=[];
        foreach (['ticket_event_notices','ticket_event_notice_revisions','ticket_event_notice_recipients','ticket_mail_outbox',
            'ticket_mail_history'] as $table) {
            $data[]=$db->query('SELECT * FROM '.$table)->fetchAll(PDO::FETCH_ASSOC);
        }
        return hash('sha256',serialize($data));
    };
    $before=$ledger();
    $absent=$editor(4);
    confirmCheck($absent['state']==='absent'&&$absent['revision']===0&&$absent['audience_state']==='known'
        &&$absent['counts']['candidate_recipients']===0&&$absent['can_prepare']&&!$absent['can_confirm']
        &&$absent['template_version_id']===1&&$absent['common']!==null&&!isset($absent['audience_hmac']),'empty proven');
    $unknown=$editor(3);
    confirmCheck($unknown['revision']===0&&$unknown['audience_state']==='unknown'&&$unknown['counts']===null
        &&!$unknown['can_prepare']&&!$unknown['can_confirm']&&!isset($unknown['audience_hmac']),'unknown audience differs from zero');
    confirmCheck($editor(5)['revision']===null&&$editor(999)['revision']===null,'unknown incident is not revision zero');
    $closed=$editor(1);$cancelled=$editor(2);
    confirmCheck($closed['state']==='confirmed'&&$closed['revision']===2&&$closed['pinned_template_version_id']===1
        &&!$closed['can_prepare']&&!$closed['can_confirm']&&$closed['common']===null&&!isset($closed['audience_hmac']),'confirmed immutable');
    confirmCheck($cancelled['state']==='cancelled'&&$cancelled['revision']===1&&$cancelled['can_prepare']
        &&!$cancelled['can_confirm']&&$cancelled['common']===null&&!isset($cancelled['audience_hmac']),'cancelled not current preview');
    $aggregate=$get('/notice?event_id=4',200,$session)['data'];
    confirmCheck($aggregate===['state'=>'known','cause'=>'cancelled','counts'=>$absent['counts'],'send_authorized'=>false],
        'aggregate contract unchanged');
    $progress=$get('/notice?operation=progress&event_id=1&revision=2',200,$session)['data'];
    confirmCheck($progress['revision']===2&&$progress['recipient_count']===1&&$progress['counts']['pending']===1,'progress unchanged');
    $get('/insecure?operation=editor&event_id=4',403,$session);
    $get('/notice?operation=editor&event_id=4',401);
    $get('/guard-off?operation=editor&event_id=4',423,$session);
    $get('/notice?operation=editor&event_id=04',422,$session);
    $get('/notice?operation=editor&event_id=4&revision=0',422,$session);
    foreach (['admin','door'] as $denied) {
        $db->prepare('UPDATE admins SET staff_role=? WHERE id=1')->execute([$denied]);
        $get('/notice?operation=editor&event_id=4',403,$session);
    }
    $db->exec("UPDATE admins SET staff_role='superadmin' WHERE id=1");
    confirmCheck($ledger()===$before,'all GET variants are read-only');

    [$saved]=$http('/notice',200,$command('draft',2,1),$auth);$httpConfirm=$command('confirm',2,2,$saved['data']['audience_hmac']);
    $before=$ledger();$restored=$editor(2);
    confirmCheck($restored===$editor(2)&&$restored['state']==='draft'&&$restored['revision']===2
        &&$restored['can_prepare']&&$restored['can_confirm']&&$restored['audience_hmac']===$saved['data']['audience_hmac']
        &&$restored['common']===$saved['data']['common']&&$restored['pinned_template_version_id']===1
        &&!str_contains(json_encode($restored,JSON_THROW_ON_ERROR),'@')&&!isset($restored['rows'],$restored['recipients'])
        &&$restored['send_authorized']===false,'restored draft no PII');
    $stale=static function () use ($editor): array {
        $state=$editor(2);
        confirmCheck($state['state']==='draft'&&$state['revision']===2&&$state['can_prepare']
            &&!$state['can_confirm']&&!isset($state['audience_hmac']),'stale draft needs preparation');
        return $state;
    };
    $other->beginTransaction();
    try {
        $other->query('SELECT id FROM events WHERE id=2 FOR UPDATE');
        $other->query('SELECT id FROM mail_template_registry WHERE id=1 FOR UPDATE');
        confirmCheck($editor(2)===$restored,'editor read does not acquire mutation locks');
    } finally {
        $other->rollBack();
    }
    $db->exec("UPDATE ticket_buyers SET email='changed@example.test' WHERE id=2");
    $stale();$http('/notice',409,$httpConfirm,$auth);
    $db->exec("UPDATE ticket_buyers SET email='fixture2@example.test' WHERE id=2");
    $db->exec('UPDATE mail_template_registry SET published_version_id=2 WHERE id=1');
    confirmCheck($stale()['template_version_id']===2&&$stale()['pinned_template_version_id']===1,'current and pin differ');
    $http('/notice',409,$httpConfirm,$auth);
    $db->exec('UPDATE mail_template_registry SET published_version_id=NULL WHERE id=1');
    $missing=$editor(2);
    confirmCheck($missing['revision']===2&&$missing['counts']!==null&&$missing['template_version_id']===null
        &&$missing['common']===null&&!$missing['can_prepare']&&!$missing['can_confirm']
        &&!isset($missing['audience_hmac']),'missing publication fails closed');
    $db->exec('UPDATE mail_template_registry SET published_version_id=1 WHERE id=1');
    $db->exec("UPDATE events SET title='Changed' WHERE id=2");$stale();
    $db->exec("UPDATE events SET title='Fixture 2' WHERE id=2");
    $db->exec("UPDATE admins SET staff_role='owner' WHERE id=1");$stale();
    $db->exec("UPDATE admins SET staff_role='superadmin' WHERE id=1");
    confirmCheck($restored===$editor(2)&&$ledger()===$before,'snapshot and ledger intact');

    [$confirmed]=$http('/notice',200,$httpConfirm,$auth);[$replayed]=$http('/notice',200,$httpConfirm,$auth);
    confirmCheck($confirmed===$replayed&&$confirmed['data']['state']==='confirmed'&&$rows()===2,'HTTP confirmation and replay');
    confirmCheck($editor(2)['state']==='confirmed'&&!isset($editor(2)['audience_hmac']),'HTTP confirmed refresh');
    confirmCheck((int)$db->query('SELECT COUNT(*) FROM ticket_mail_outbox')->fetchColumn()===0,'zero outbox or transport');
    $db->exec('UPDATE admins SET credential_epoch=2 WHERE id=1');
    $get('/notice?operation=editor&event_id=4',401,$session);
    echo "BR2461_EDITOR_PASS\n";
} finally {
    if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}
    if(is_dir($root)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $f)$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());rmdir($root);}
    if(isset($db)&&$db->inTransaction())$db->rollBack();$server->exec('DROP DATABASE '.$name);
}
echo "BRVTAL_MARKED_DATABASE_PASS: ticketing-event-notice-confirm.php\n";
