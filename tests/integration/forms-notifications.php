<?php
declare(strict_types=1);
// @brvtal-ci database
require_once __DIR__.'/../../config/form_notifications.php';

function formsNotifyCheck(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException('Forms notification: '.$why);
}
$prefix=(string)getenv('BRVTAL_TEST_DB_NAME');
formsNotifyCheck(getenv('BRVTAL_INTEGRATION_TESTS')==='1' && getenv('BRVTAL_TEST_DB_HOST')==='127.0.0.1'
    && preg_match('/\Abrvtal_test[a-zA-Z0-9_]*\z/D',$prefix)===1 && strlen($prefix)<=40,'isolated database');
$port=(int)(getenv('BRVTAL_TEST_DB_PORT') ?: 3306);
$user=(string)getenv('BRVTAL_TEST_DB_USER'); $pass=(string)getenv('BRVTAL_TEST_DB_PASS');
$dsn="mysql:host=127.0.0.1;port=$port;charset=utf8mb4";
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
putenv('BRVTAL_TICKET_MAIL_TESTING=1');
putenv('BRVTAL_TICKET_MAIL_MODE=mock');
$config=['contact'=>['capture'=>['enabled'=>true,'privacy_approved'=>true,'retention_days'=>2,
    'notice_version'=>'fixture','retention_policy_key'=>'fixture']],
    'forms'=>['notifications'=>['enabled'=>true,'privacy_approved'=>true,'recipient'=>'forms@brvtal.invalid']]];
$GLOBALS['config']=$config;
$payload=['name'=>'Synthetic name','email'=>'visitor@example.invalid','subject'=>'Private subject',
    'message'=>'Private message fixture'];
if (($argv[1] ?? '')==='--child') {
    $name=$argv[2] ?? '';
    formsNotifyCheck(preg_match('/\Abrvtal_test[a-zA-Z0-9_]*_notify_[a-f0-9]{8}\z/D',$name)===1,'child DB');
    $db=new PDO($dsn.';dbname='.$name,$user,$pass,$opts);
    echo "ready\n"; flush();
    echo json_encode(brvtalFormsNotificationsProcess($db,$config),JSON_THROW_ON_ERROR);
    exit;
}
$server=new PDO($dsn,$user,$pass,$opts);
$name=$prefix.'_notify_'.bin2hex(random_bytes(4));
$server->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4');
try {
    $db=new PDO($dsn.';dbname='.$name,$user,$pass,$opts);
    foreach (['migration_forms_entries_01.sql','migration_forms_registry_01.sql',
        'migration_ticketing_mail_outbox_01.sql','migration_ticket_mail_html_01.sql',
        'migration_ticketing_mail_history_01.sql'] as $file) {
        $sql=preg_replace('/^\h*--[^\r\n]*$/m','',(string)file_get_contents(__DIR__.'/../../database/'.$file));
        foreach (explode(';',$sql) as $statement) if (trim($statement)!=='') $db->exec($statement);
    }
    $off=$config; $off['forms']['notifications']['enabled']=false;
    $count=static fn(string $table): int=>(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    $legacy=str_repeat('a',32); $fresh=str_repeat('b',32);
    formsNotifyCheck(brvtal_contact_capture($db,$payload,$legacy,$off),'legacy capture');
    formsNotifyCheck(!brvtal_contact_capture($db,$payload,$legacy,$config),'legacy replay after cutover');
    formsNotifyCheck(brvtal_contact_capture($db,$payload,$fresh,$config),'new capture');
    formsNotifyCheck(!brvtal_contact_capture($db,$payload,$fresh,$off),'bridge replay across rollback');
    formsNotifyCheck(brvtalFormsNotificationsProcess($db,$off)['enqueued']===0,'off');
    putenv('BRVTAL_TICKET_MAIL_MODE=disabled');
    formsNotifyCheck(brvtalFormsNotificationsProcess($db,$config)['enqueued']===0,'transport disabled');
    putenv('BRVTAL_TICKET_MAIL_MODE=mock');
    $bad=$config; $bad['forms']['notifications']['recipient']='visitor@example.invalid';
    try { brvtalFormsNotificationsProcess($db,$bad); throw new RuntimeException('relay accepted'); }
    catch (DomainException $e) { formsNotifyCheck($e->getMessage()==='FORM_NOTIFICATION_RECIPIENT_INVALID','relay rejected'); }
    $db->exec("CREATE TRIGGER fixture_history_failure BEFORE INSERT ON ticket_mail_history FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    formsNotifyCheck(brvtalFormsNotificationsProcess($db,$config)['failed']===1,'history failure');
    formsNotifyCheck($count('ticket_mail_outbox')===0 && $count('form_entries')===2,'atomic rollback');
    $db->exec('DROP TRIGGER fixture_history_failure');
    $db->beginTransaction();
    $db->query("SELECT entry_id FROM form_entries WHERE idempotency_digest=UNHEX('".bin2hex(brvtal_contact_capture_key($fresh))."') FOR UPDATE")->fetchColumn();
    $workers=[];
    try {
        for ($i=0;$i<2;++$i) {
            $p=proc_open([PHP_BINARY,__FILE__,'--child',$name],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            formsNotifyCheck(is_resource($p),'worker start'); fclose($pipes[0]);
            $workers[]=[$p,$pipes[1],$pipes[2]];
            stream_set_timeout($pipes[1],10);
            formsNotifyCheck(fgets($pipes[1])==="ready\n",'worker ready');
        }
        $db->commit();
        $enqueued=0;
        foreach ($workers as [$p,$out,$err]) {
            $stats=json_decode(stream_get_contents($out),true,16,JSON_THROW_ON_ERROR);
            $errors=stream_get_contents($err); fclose($out); fclose($err);
            formsNotifyCheck(proc_close($p)===0 && $errors==='' && $stats['failed']===0,'worker completed');
            $enqueued+=$stats['enqueued'];
        }
        formsNotifyCheck($enqueued===1,'one concurrent winner');
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($workers as [$p,$out,$err]) {
            if (is_resource($out)) fclose($out);
            if (is_resource($err)) fclose($err);
            if (is_resource($p)) { proc_terminate($p); proc_close($p); }
        }
    }
    formsNotifyCheck($count('ticket_mail_outbox')===1 && $count('ticket_mail_history')===1,'one outbox and history');
    formsNotifyCheck(brvtalFormsNotificationsProcess($db,$config)['enqueued']===0,'idempotent batch');
    formsNotifyCheck($db->query("SELECT state FROM form_notification_intents WHERE action_key='contact_notify'")->fetchColumn()==='pending','legacy never replayed');
    $mail=$db->query('SELECT * FROM ticket_mail_outbox')->fetch(PDO::FETCH_ASSOC);
    $history=$db->query('SELECT * FROM ticket_mail_history')->fetch(PDO::FETCH_ASSOC);
    formsNotifyCheck($mail['recipient_email']==='forms@brvtal.invalid'
        && str_starts_with($mail['related_ref'],'form:contact:')
        && $history['message_key']===$mail['message_key'] && (int)$history['outbox_id']===(int)$mail['id']
        && $history['event_id']===null && $history['order_id']===null
        && $history['buyer_id']===null && $history['ticket_id']===null,'explicit relation without ticket IDs');
    formsNotifyCheck(str_contains($mail['body_html'],'https://brvtal.invalid/discadmin/?module=forms')
        && str_contains($mail['body_text'],substr($mail['related_ref'],-32))
        && $mail['template_key']==='form_entry_received','protected CTA and snapshot');
    foreach ($payload as $value) formsNotifyCheck(!str_contains($mail['body_text'],$value)
        && !str_contains($mail['body_html'],$value),'no submission content');
    $requests=0; $firstPayload=null;
    $request=static function(array $data,array $headers) use (&$requests,&$firstPayload,$mail): array {
        ++$requests;
        formsNotifyCheck($data['to']===['forms@brvtal.invalid'] && str_contains($data['html'],'module=forms')
            && in_array('Authorization: Bearer ',$headers,true)
            && in_array('Idempotency-Key: '.$mail['message_key'],$headers,true),'mock provider only');
        if ($requests===1) {
            $firstPayload=$data;
            return ['status'=>429,'body'=>'{}','retry_after'=>60];
        }
        formsNotifyCheck($data===$firstPayload,'immutable provider snapshot after quota');
        return ['status'=>200,'body'=>'{"id":"fixture-form-mail"}'];
    };
    formsNotifyCheck(brvtal_ticket_mail_deliver_one($db,$request)==='retry' && $requests===1,'provider quota');
    formsNotifyCheck($db->query('SELECT last_error_code FROM ticket_mail_outbox')->fetchColumn()==='rate_limited'
        && $db->query('SELECT delivery_state FROM ticket_mail_history')->fetchColumn()==='queued'
        && $count('form_entries')===2,'quota preserves entry and queue');
    formsNotifyCheck(brvtal_ticket_mail_deliver_one($db,$request)==='idle','respect retry interval');
    $db->exec('UPDATE ticket_mail_outbox SET next_attempt_at=UTC_TIMESTAMP()');
    $state=brvtal_ticket_mail_deliver_one($db,$request);
    formsNotifyCheck($state==='accepted' && $requests===2 && $count('ticket_mail_outbox')===1,'provider accepted once');
    formsNotifyCheck($db->query('SELECT delivery_state FROM ticket_mail_history')->fetchColumn()==='accepted','history receipt');
    formsNotifyCheck(brvtal_contact_capture($db,$payload,str_repeat('c',32),$config),'next capture');
    $db->exec("UPDATE form_entries SET state='redacted',payload_json=NULL,redacted_at_utc=UTC_TIMESTAMP(6)
        WHERE idempotency_digest=UNHEX('".bin2hex(brvtal_contact_capture_key(str_repeat('c',32)))."')");
    formsNotifyCheck(brvtalFormsNotificationsProcess($db,$config)['suppressed']===1,'redaction suppresses intent');
    formsNotifyCheck($count('ticket_mail_outbox')===1,'no redacted mail');
    // Published custom form: use the same capture and immutable publication contracts.
    $public=str_repeat('d',32);
    $fields=[['id'=>'message','order'=>0,'label'=>'Mensaje','type'=>'text','required'=>true,'max_length'=>100],
        ['id'=>'consent_ok','order'=>1,'label'=>'Consentimiento','type'=>'consent','required'=>true,'purpose'=>'privacy','notice_version'=>'fixture-v1']];
    $definition=json_encode(['form_key'=>'fixture','version_number'=>1,'fields'=>$fields],JSON_THROW_ON_ERROR);
    $digest=hash('sha256',$definition,true);
    $policy=['notice_version'=>'fixture-v1','notice_text'=>'Aviso sintético','purpose_key'=>'fixture',
        'retention_policy_key'=>'fixture','form_title'=>'Formulario sintético'];
    $db->prepare('INSERT INTO form_definition_versions VALUES (?,?,?,?,UTC_TIMESTAMP(6))')->execute(['fixture',1,$digest,$definition]);
    $db->prepare('INSERT INTO form_publication_policies VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(6))')
        ->execute(['fixture',1,$digest,'fixture-v1',json_encode($policy,JSON_THROW_ON_ERROR),'{"actions":["form_entry_received"]}']);
    $db->prepare("INSERT INTO form_definition_registry(form_key,public_id,slug,draft_json,state,published_version_number,created_at_utc,updated_at_utc)
        VALUES ('fixture',UNHEX(?),'fixture','{}','active',1,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")->execute([$public]);
    $config['forms']+=['privacy_approved'=>true,'public_submit_enabled'=>true,'public_submit_policies'=>[$public=>[
        'version_number'=>1,'notice_version'=>'fixture-v1','purpose_key'=>'fixture','retention_policy_key'=>'fixture','retention_days'=>3]]];
    brvtalFormsSubmit($db,$config,$public,1,str_repeat('e',32),'{"message":"Contenido confidencial sintético","consent_ok":true}');
    $update=$db->prepare("UPDATE form_publication_policies SET privacy_policy_json=? WHERE form_key='fixture'");
    // Simulate corrupt publication data in this isolated DB only.
    $update->execute([json_encode(array_replace($policy,['form_title'=>'<invalid>']),JSON_THROW_ON_ERROR)]);
    formsNotifyCheck(brvtalFormsNotificationsProcess($db,$config)['failed']===1
        && $count('form_entries')===4 && $count('ticket_mail_outbox')===1,'renderer failure rolls back');
    $update->execute([json_encode($policy,JSON_THROW_ON_ERROR)]);
    formsNotifyCheck(brvtalFormsNotificationsProcess($db,$config)['enqueued']===1
        && $count('ticket_mail_history')===2,'custom form retry');
    $custom=$db->query("SELECT body_html,body_text FROM ticket_mail_outbox WHERE related_ref LIKE 'form:fixture:%'")->fetch(PDO::FETCH_ASSOC);
    formsNotifyCheck(is_array($custom) && str_contains($custom['body_text'],'Formulario sintético')
        && !str_contains($custom['body_text'],'Contenido confidencial') && !str_contains($custom['body_html'],'Contenido confidencial'),'custom snapshot without payload');
} finally { $server->exec('DROP DATABASE '.$name); }
echo "BRVTAL_MARKED_DATABASE_PASS: forms-notifications.php\n";
