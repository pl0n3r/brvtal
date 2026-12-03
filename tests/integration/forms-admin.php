<?php
declare(strict_types=1);
require_once __DIR__.'/../../config/forms_admin.php';

function formsAdminCheck(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException('Forms admin fixture: '.$message);
}
function formsAdminHttp(string $url,int $expected,string $cookie='',string $method='GET',?array $body=null,string $csrf=''): array {
    $headers=$cookie===''?'':"Cookie: ".$cookie."\r\n";
    if ($body!==null) $headers.="Content-Type: application/json\r\nX-CSRF-Token: ".$csrf."\r\n";
    $ctx=stream_context_create(['http'=>['method'=>$method,'ignore_errors'=>true,'timeout'=>5,
        'header'=>$headers,'content'=>$body===null?'':json_encode($body,JSON_THROW_ON_ERROR)]]);
    $raw=file_get_contents($url,false,$ctx);
    $headers=http_get_last_response_headers();
    formsAdminCheck(preg_match('/^HTTP\/\S+ '.$expected.' /',$headers[0] ?? '')===1,'HTTP status '.$expected);
    formsAdminCheck(stripos(implode("\n",$headers),'Cache-Control: no-store')!==false,'no-store');
    if (stripos(implode("\n",$headers),'Content-Type: text/csv; charset=utf-8')!==false) {
        formsAdminCheck($expected===200 && stripos(implode("\n",$headers),
            'Content-Disposition: attachment; filename="forms-responses.csv"')!==false,'fixed attachment');
        $stream=fopen('php://memory','w+b');
        fwrite($stream,(string)$raw); rewind($stream);
        $rows=[];
        while (($row=fgetcsv($stream,0,',','"',''))!==false) $rows[]=$row;
        fclose($stream);
        return $rows;
    }
    return json_decode((string)$raw,true,flags:JSON_THROW_ON_ERROR);
}
if (getenv('BRVTAL_INTEGRATION_TESTS')!=='1') throw new RuntimeException('Disposable MariaDB required');
$prefix=(string)getenv('BRVTAL_TEST_DB_NAME');
formsAdminCheck(preg_match('/\Abrvtal_test[a-zA-Z0-9_]*\z/',$prefix)===1,'test namespace');
$host=(string)(getenv('BRVTAL_TEST_DB_HOST') ?: '127.0.0.1');
$port=(int)(getenv('BRVTAL_TEST_DB_PORT') ?: 3306);
$user=(string)(getenv('BRVTAL_TEST_DB_USER') ?: 'root');
$pass=(string)(getenv('BRVTAL_TEST_DB_PASS') ?: '');
$name=$prefix.'_forms_read_'.bin2hex(random_bytes(4));
$dsn="mysql:host=$host;port=$port;charset=utf8mb4";
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO($dsn,$user,$pass,$options);
$server->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$root=sys_get_temp_dir().'/brvtal-forms-read-'.bin2hex(random_bytes(8));
$process=null;
try {
    $pdo=new PDO($dsn.';dbname='.$name,$user,$pass,$options);
    $sql=(string)file_get_contents(__DIR__.'/../../database/migration_forms_entries_01.sql');
    foreach (preg_split('/;\s*(?=CREATE TABLE|$)/i',$sql) ?: [] as $part) if(trim($part)!=='') $pdo->exec($part);
    $pdo->exec((string)file_get_contents(__DIR__.'/../../database/migration_forms_management_01.sql'));
    $pdo->exec("CREATE TABLE admins (id INT PRIMARY KEY,staff_role VARCHAR(32) NOT NULL,is_active TINYINT NOT NULL,credential_epoch BIGINT NOT NULL)");
    $pdo->exec("INSERT INTO admins VALUES (1,'owner',1,1),(2,'superadmin',1,1),(3,'admin',1,1),(4,'door',1,1),(5,'buyer',1,1),(6,'owner',1,1)");
    $versions=[];
    $insert=$pdo->prepare('INSERT INTO form_definition_versions VALUES (?,?,?,?,?)');
    foreach ([['contact',1,'Mensaje antiguo'],['contact',2,'Mensaje nuevo'],['feedback',1,'Comentario'],['empty_form',1,'Vacío']] as [$form,$version,$label]) {
        $definition=json_encode(['fields'=>[['id'=>'message','type'=>'textarea','label'=>$label]]],JSON_THROW_ON_ERROR);
        $digest=hash('sha256',$definition,true);
        $insert->execute([$form,$version,$digest,$definition,'2026-11-01 00:00:00']);
        $versions[$form.$version]=$digest;
    }
    $entry=$pdo->prepare('INSERT INTO form_entries (entry_id,form_key,version_number,definition_sha256,idempotency_digest,payload_json,created_at_utc,purpose_key,notice_version,retention_policy_key,retention_until_utc,state,redacted_at_utc) VALUES (UNHEX(?),?,?,?,?,?,?,?,?,?,?,?,?)');
    $intent=$pdo->prepare("INSERT INTO form_notification_intents VALUES (UNHEX(?),'contact_notify',?,?)");
    for($i=1;$i<=64;$i++){
        $form=$i<=60?'contact':'feedback'; $version=$i<=30?1:($form==='contact'?2:1);
        $id=sprintf('%032x',$i); $date=$i===1?'2026-11-10 04:59:59.999999':($i===2?'2026-11-11 05:00:00':'2026-11-10 05:00:00');
        $state=$i===3?'redacted':($i%2===0?'reviewed':'received');
        $payload=$state==='redacted'?null:json_encode(['message'=>'<script>synthetic fixture</script>','token'=>'not-for-disclosure'],JSON_THROW_ON_ERROR);
        $entry->execute([$id,$form,$version,$versions[$form.$version],hash('sha256',$id,true),$payload,$date,
            'fixture','fixture-v1','fixture-only','2099-12-01 00:00:00',$state,$state==='redacted'?'2026-11-12 00:00:00':null]);
        $intent->execute([$id,$i===3?'suppressed':($i%2===0?'enqueued':'pending'),$date]);
    }
    // Real RSVP migration; associations survive unlinking and may span old form keys.
    $pdo->exec('CREATE TABLE events (id INT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $pdo->exec('INSERT INTO events VALUES (1),(2),(3)');
    foreach (['migration_forms_registry_01.sql','migration_forms_rsvp_01.sql'] as $file) {
        $sql=preg_replace('/^\h*--[^\r\n]*$/m','',(string)file_get_contents(__DIR__.'/../../database/'.$file));
        foreach (explode(';',$sql) as $stmt) if (trim($stmt)!=='') $pdo->exec($stmt);
    }
    $pdo->exec("INSERT INTO form_publication_policies
        SELECT form_key,version_number,definition_sha256,'fixture-v1','{}','{}',UTC_TIMESTAMP(6)
        FROM form_definition_versions WHERE (form_key='contact' AND version_number=2) OR form_key='feedback'");
    $pdo->exec("INSERT INTO form_definition_registry(form_key,public_id,slug,draft_json,state,published_version_number,created_at_utc,updated_at_utc)
        VALUES ('contact',UNHEX(REPEAT('a',32)),'contact','{}','active',2,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
        ('feedback',UNHEX(REPEAT('b',32)),'feedback','{}','active',1,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
    $pdo->exec("INSERT INTO event_rsvp_forms VALUES (1,UNHEX(REPEAT('b',32)),10),(2,UNHEX(REPEAT('a',32)),10)");
    $association=$pdo->prepare('INSERT INTO event_rsvp_entries (entry_id,event_id) VALUES (UNHEX(?),?)');
    foreach ([1=>[2,3,4,32,61],2=>[5,62]] as $event=>$entries) {
        foreach ($entries as $number) $association->execute([sprintf('%032x',$number),$event]);
    }
    $snapshot=static fn()=>[
        $pdo->query('SELECT * FROM form_entries ORDER BY entry_id')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM form_notification_intents ORDER BY entry_id,action_key')->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM event_rsvp_entries ORDER BY entry_id')->fetchAll(PDO::FETCH_ASSOC),
    ];
    $before=$snapshot();
    formsAdminCheck(!brvtalFormsAdminEnabled([])&&!brvtalFormsAdminEnabled(['forms'=>['admin_read_enabled'=>true]]),'privacy default closed');
    // Use canonical PHP session login/revalidation in an isolated loopback root, never production credentials.
    formsAdminCheck(mkdir($root,0700),'create fixture root');
    foreach (['api','config','sessions'] as $dir) mkdir($root.'/'.$dir,0700);
    foreach (['api/admin-forms.php','config/forms_admin.php','config/admin_auth.php','config/admin_session_revalidation.php',
        'config/bootstrap.php','config/public_health.php','config/db_connect_recovery.php'] as $file) {
        formsAdminCheck(copy(dirname(__DIR__,2).'/'.$file,$root.'/'.$file),'copy fixture file');
    }
    $config=['db'=>['host'=>$host,'port'=>$port,'name'=>$name,'user'=>$user,'pass'=>$pass],
        'forms'=>['admin_read_enabled'=>true,'privacy_approved'=>true,'admin_manage_enabled'=>true]];
    $configFile=$root.'/config/config.php';
    file_put_contents($configFile,'<?php return '.var_export($config,true).';',LOCK_EX);
    chmod($configFile,0600);
    $login=$root.'/fixture-login.php';
    file_put_contents($login, '<?php require __DIR__."/config/admin_auth.php"; brvtal_admin_login_session((int)$argv[1]); echo session_name()."=".session_id()." ".brvtal_admin_csrf_token();');
    $cookies=[]; $tokens=[];
    for($i=1;$i<=6;$i++){
        $p=proc_open([PHP_BINARY,'-d','session.save_path='.$root.'/sessions',$login,(string)$i],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        formsAdminCheck(is_resource($p),'session fixture process');
        fclose($pipes[0]); [$cookies[$i],$tokens[$i]]=explode(' ',stream_get_contents($pipes[1]),2); fclose($pipes[1]);
        fclose($pipes[2]); formsAdminCheck(proc_close($p)===0 && preg_match('/^BRVTAL_ADMIN=[a-zA-Z0-9,-]+$/D',$cookies[$i])===1,'canonical session');
    }
    unlink($login);
    $pdo->exec('UPDATE admins SET is_active=0 WHERE id=6');
    $socket=stream_socket_server('tcp://127.0.0.1:0');
    formsAdminCheck(is_resource($socket),'loopback socket');
    $address=stream_socket_get_name($socket,false); fclose($socket);
    $process=proc_open([PHP_BINARY,'-d','session.save_path='.$root.'/sessions','-d','sendmail_path=/bin/false','-d','session.cache_limiter=private','-S',$address,'-t',$root],
        [0=>['pipe','r'],1=>['file',$root.'/http.log','a'],2=>['file',$root.'/http.log','a']],$pipes);
    formsAdminCheck(is_resource($process),'HTTP fixture');
    fclose($pipes[0]);
    for($i=0;$i<50;$i++){
        $probe=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.2);
        if(is_resource($probe)){fclose($probe);break;} usleep(100000);
    }
    formsAdminCheck($i<50,'loopback ready');
    $url='http://'.$address.'/api/admin-forms.php';
    $get=static fn(array $q,int $status=200,int $actor=1)=>formsAdminHttp($url.'?'.http_build_query($q),$status,$actor===0?'':$cookies[$actor]);
    $id=static fn(int $i):string=>sprintf('%032x',$i);
    $detail=['view'=>'detail','form_key'=>'contact','entry_id'=>$id(1)];
    $get($detail,401,0); $get($detail,401,6);
    foreach([3,4,5] as $role) $get($detail,403,$role);
    $catalogResult=$get([],200,2)['data'];
    formsAdminCheck($catalogResult['management_enabled']===true,'authorized management capability');
    $catalog=$catalogResult['items'];
    formsAdminCheck(count($catalog)===3 && (int)$catalog[0]['total']===60 && (int)$catalog[0]['new_count']===29
        && (int)$catalog[0]['latest_version']===2 && (int)$catalog[1]['total']===0 && (int)$catalog[2]['total']===4,'actual catalog counts and empty form');
    $query=['view'=>'list','form_key'=>'contact','limit'=>'7'];
    $seen=[];
    do {
        $page=$get($query)['data'];
        formsAdminCheck($page['total']===60,'scope total');
        formsAdminCheck(count($page['items'])<=7 && (!$page['has_more'] || count($page['items'])===7),'requested page size');
        foreach($page['items'] as $item){
            formsAdminCheck($item['form_key']==='contact'&&($item['revision']===0||$item['revision']===null)&&!array_key_exists('payload_json',$item)&&!array_key_exists('fields',$item)&&!isset($seen[$item['entry_id']]),'minimal unique list');
            $seen[$item['entry_id']]=true;
        }
        $query['cursor']=$page['next_cursor'];
    } while($page['has_more']);
    formsAdminCheck(count($seen)===60,'stable cursor with tied timestamps');
    $eventScope=['view'=>'list','event_id'=>'1','limit'=>'2'];
    $get($eventScope,401,0); $get($eventScope,401,6);
    foreach ([3,4,5] as $role) $get($eventScope,403,$role);
    $eventSeen=[]; $eventCursor=null;
    do {
        $eventPage=$get($eventScope+($eventCursor===null?[]:['cursor'=>$eventCursor]))['data'];
        formsAdminCheck($eventPage['total']===5 && count($eventPage['items'])<=2,'event-only total and page size');
        foreach ($eventPage['items'] as $item) {
            formsAdminCheck(!array_key_exists('payload_json',$item) && !in_array($item['entry_id'],$eventSeen,true),'minimal unique RSVP row');
            $eventSeen[]=$item['entry_id'];
        }
        $eventCursor=$eventPage['next_cursor'];
    } while ($eventPage['has_more']);
    sort($eventSeen);
    formsAdminCheck($eventSeen===array_map($id,[2,3,4,32,61]),'historical event scope across forms and versions');
    $get($eventScope+['cursor'=>$id(5)],422);
    $get($eventScope+['cursor'=>$id(6)],422);
    $get($eventScope+['form_key'=>'feedback','cursor'=>$id(2)],422);
    $combined=$get($eventScope+['form_key'=>'contact','state'=>'reviewed','from'=>'2026-11-10','to'=>'2026-11-10'])['data'];
    formsAdminCheck($combined['total']===2 && array_column($combined['items'],'entry_id')===[$id(32),$id(4)],'event plus existing filters');
    $otherEvent=$get(array_replace($eventScope,['event_id'=>'2']))['data'];
    formsAdminCheck($otherEvent['total']===2 && array_column($otherEvent['items'],'entry_id')===[$id(62),$id(5)],'other event isolated');
    foreach (['3','4294967295'] as $empty) formsAdminCheck($get(array_replace($eventScope,['event_id'=>$empty]))['data']['total']===0,'empty scope');
    foreach (['0','-1','01','4294967296','1.0','1 OR 1=1',['1']] as $bad) $get(array_replace($eventScope,['event_id'=>$bad]),422);
    $get(['view'=>'list'],422);
    $get(['view'=>'catalog','event_id'=>'1'],422);
    $get($detail+['event_id'=>'1'],422);
    $pdo->exec('DELETE FROM event_rsvp_forms WHERE event_id=1');
    formsAdminCheck($get($eventScope)['data']['total']===5,'unlink retains historic association');
    $received=['view'=>'list','form_key'=>'contact','state'=>'received','limit'=>'2'];
    $first=$get($received)['data'];
    $anchor=$first['next_cursor'];
    formsAdminCheck(is_string($anchor),'received cursor');
    $change=$pdo->prepare('UPDATE form_entries SET state=? WHERE entry_id=UNHEX(?)');
    $change->execute(['reviewed',$anchor]);
    try {
        $next=$get($received+['cursor'=>$anchor])['data'];
        formsAdminCheck(count($next['items'])===2 && $next['total']===28,'cursor survives reviewed anchor');
    } finally {
        $change->execute(['received',$anchor]);
    }
    $filtered=$get(['view'=>'list','form_key'=>'contact','from'=>'2026-11-10','to'=>'2026-11-10','state'=>'reviewed'])['data'];
    formsAdminCheck($filtered['total']===29,'Bogota half-open UTC range plus state');
    $result=$get($detail)['data'];
    formsAdminCheck($result['version_number']==1 && $result['revision']===0 && $result['fields'][0]['label']==='Mensaje antiguo'
        && $result['fields'][0]['value']==='<script>synthetic fixture</script>' && count($result['fields'])===1
        && $result['notifications'][0]['state']==='pending' && !array_key_exists('payload_json',$result)&&!array_key_exists('definition_json',$result),'historical projected detail and durable intent');
    $result=$get(array_replace($detail,['entry_id'=>$id(4)]))['data'];
    formsAdminCheck($result['notifications'][0]['state']==='enqueued','persisted synthetic enqueued intent; handoff belongs to #2066');
    $result=$get(array_replace($detail,['entry_id'=>$id(3)]))['data'];
    formsAdminCheck($result['fields'][0]['value']===null && $result['notifications'][0]['state']==='suppressed','redacted detail');
    $get(array_replace($detail,['form_key'=>'feedback']),404);
    $get(array_replace($detail,['entry_id'=>$id(999)]),404);
    foreach([['cursor'=>$id(61)],['cursor'=>'bad'],['limit'=>'101'],['state'=>'unknown'],['from'=>'2026-02-30'],['from'=>'2026-11-12','to'=>'2026-11-10'],['query'=>'fixture'],['form_key'=>['contact']]] as $bad) {
        $get(array_replace(['view'=>'list','form_key'=>'contact'],$bad),422);
    }
    formsAdminHttp($url,405,$cookies[1],'PUT');
    formsAdminCheck($snapshot()===$before,'all stored rows unchanged by API reads');
    $post=static fn(array $body,int $status=200,int $actor=1,?string $csrf=null)=>formsAdminHttp(
        $url,$status,$actor===0?'':$cookies[$actor],'POST',$body,$csrf??($tokens[$actor]??''));
    $action=['action'=>'transition','form_key'=>'contact','entry_id'=>$id(1),'expected_revision'=>0,'state'=>'in_progress'];
    $post($action,401,0); $post($action,401,6);
    foreach([3,4,5] as $role) $post($action,403,$role);
    $post($action,419,1,'incorrect');
    $post(array_replace($action,['form_key'=>'feedback']),404);
    $post(array_replace($action,['entry_id'=>$id(3)]),409);
    $post(array_replace($action,['state'=>'resolved']),409);
    $post(array_replace($action,['expected_revision'=>'0']),422);
    $post($action+['payload'=>'not allowed'],422);
    formsAdminCheck($post($action)['data']['revision']===1,'first transition');
    formsAdminCheck($post($action,409)['error']==='STALE_REVISION','optimistic conflict');
    $note=['action'=>'note','form_key'=>'contact','entry_id'=>$id(1),'expected_revision'=>1,'note'=>'Revisar internamente'];
    $post(array_replace($note,['note'=>str_repeat('a',1001)]),422);
    $post(array_replace($note,['note'=>'   ']),422);
    formsAdminCheck($post($note,200,2)['data']['revision']===2,'note revision');
    $managed=$get($detail)['data'];
    formsAdminCheck($managed['state']==='received' && $managed['management_state']==='in_progress'
        && $managed['revision']===2 && count($managed['notes'])===1
        && $managed['notes'][0]['note_text']==='Revisar internamente'
        && (int)$managed['notes'][0]['actor_admin_id']===2,'separate privacy state and audited note');
    $list=$get(['view'=>'list','form_key'=>'contact','management_state'=>'in_progress','limit'=>'100'])['data'];
    formsAdminCheck($list['total']===31 && count($list['items'])===31,'management filter and initial reviewed state');
    $managedList=array_values(array_filter($list['items'],static fn($item)=>$item['entry_id']===$id(1)));
    formsAdminCheck(count($managedList)===1 && $managedList[0]['revision']===2,'list revision is JSON integer');
    foreach(['resolved','archived','in_progress','spam','archived','in_progress'] as $i=>$state) {
        $post(array_replace($action,['expected_revision'=>$i+2,'state'=>$state]));
    }
    $pdo->exec("CREATE TRIGGER forms_management_fail BEFORE INSERT ON form_entry_management FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rollback'");
    try {
        $post(array_replace($note,['expected_revision'=>8]),503);
        formsAdminCheck($get($detail)['data']['revision']===8,'failed append rollback');
    } finally {
        $pdo->exec('DROP TRIGGER forms_management_fail');
    }
    formsAdminCheck($snapshot()===$before,'management actions do not alter entry or intent rows');
    $pdo->exec("UPDATE form_entries SET retention_until_utc='2026-11-13 00:00:00' WHERE entry_id=UNHEX('".$id(1)."')");
    $post(array_replace($note,['expected_revision'=>8]),409);
    $expired=$get($detail)['data'];
    formsAdminCheck($expired['notes']===[] && $expired['revision']===null && $expired['management_state']===null,'expired notes hidden');
    $pdo->exec("UPDATE form_entries SET retention_until_utc='2099-12-01 00:00:00',state='redacted',payload_json=NULL,redacted_at_utc='2026-11-13 00:00:00' WHERE entry_id=UNHEX('".$id(1)."')");
    $post(array_replace($note,['expected_revision'=>8]),409);
    formsAdminCheck($get($detail)['data']['notes']===[],'redacted notes hidden');
    formsAdminCheck((int)$pdo->query('SELECT COUNT(*) FROM form_entry_management')->fetchColumn()===8,'append-only audit, no rejected rows');
    $export=['action'=>'export','form_key'=>'contact'];
    $post($export,401,0); $post($export,401,6);
    foreach ([3,4,5] as $role) $post($export,403,$role);
    $post($export,419,1,'incorrect');
    foreach ([['cursor'=>$id(2)],['limit'=>'50'],['view'=>'list'],['state'=>'unknown'],
        ['form_key'=>['contact']],['from'=>'2026-02-30']] as $bad) {
        $post(array_replace($export,$bad),422);
    }
    formsAdminHttp($url.'?form_key=feedback',422,$cookies[1],'POST',$export,$tokens[1]);
    $pdo->exec("UPDATE form_entries SET retention_until_utc='2026-11-13 00:00:00' WHERE entry_id=UNHEX('".$id(4)."')");
    $payload=$pdo->prepare('UPDATE form_entries SET payload_json=? WHERE entry_id=UNHEX(?)');
    $malicious=" \t=1+1,\"quoted\"\r\nnext";
    $payload->execute([json_encode(['message'=>$malicious,'token'=>'not-for-disclosure']),$id(2)]);
    $exportSnapshot=[$snapshot(),$pdo->query('SELECT * FROM form_entry_management ORDER BY entry_id,revision')->fetchAll()];
    $rows=$post($export,200,2);
    formsAdminCheck(array_shift($rows)===['entry_id','form_key','version_number','state','management_state',
        'created_at_utc','field_id','field_label','field_type','value'],'CSV fixed columns');
    formsAdminCheck(count($rows)===57,'all eligible entries, not first page');
    $byId=array_column($rows,null,0);
    formsAdminCheck(!isset($byId[$id(1)],$byId[$id(3)],$byId[$id(4)]) &&
        !isset($byId[$id(1)]) && !isset($byId[$id(3)]) && !isset($byId[$id(4)]) &&
        $byId[$id(2)][7]==='Mensaje antiguo' && $byId[$id(2)][9]==="'".$malicious &&
        $byId[$id(32)][7]==='Mensaje nuevo','expiry/redaction, historical labels and escaped formula');
    foreach ($rows as $row) formsAdminCheck(count($row)===10 && $row[1]==='contact'
        && $row[6]==='message' && !str_contains(implode('|',$row),'not-for-disclosure')
        && !str_contains(implode('|',$row),'Revisar internamente'),'scope and minimization');
    formsAdminCheck(count($post($export+['state'=>'reviewed','management_state'=>'in_progress',
        'from'=>'2026-11-10','to'=>'2026-11-10']))===29,'complete combined list filters');
    formsAdminCheck(count($post(array_replace($export,['form_key'=>'feedback'])))===5,'other form scope');
    formsAdminCheck(count($post(array_replace($export,['form_key'=>'empty_form'])))===1,'header-only empty export');
    formsAdminCheck(count($post($export+['state'=>'redacted']))===1,'redacted filter yields no content');
    $eventExport=['action'=>'export','event_id'=>'1'];
    $post($eventExport,401,0); $post($eventExport,401,6);
    foreach ([3,4,5] as $role) $post($eventExport,403,$role);
    $post($eventExport,419,1,'incorrect');
    foreach (['0','4294967296',1,['1']] as $bad) $post(array_replace($eventExport,['event_id'=>$bad]),422);
    $post(['action'=>'export'],422);
    $eventRows=$post($eventExport,200,2);
    array_shift($eventRows);
    $exportedIds=array_column($eventRows,0); sort($exportedIds);
    formsAdminCheck($exportedIds===array_map($id,[2,32,61]),'event CSV across form keys, no redacted/expired/other event data');
    formsAdminCheck(count($post($eventExport+['form_key'=>'contact']))===3,'event and form CSV scope');
    formsAdminCheck(count($post($eventExport+['state'=>'redacted']))===1,'redacted event export remains header-only');
    formsAdminCheck(count($post(array_replace($eventExport,['event_id'=>'3'])))===1,'empty event CSV');
    foreach (["=1","+1","-1","@SUM(1)","\u{200B}＝1","\rnormal"] as $formula) {
        formsAdminCheck(brvtalFormsAdminCsvCell($formula)==="'".$formula,'neutralize formula/control');
    }
    formsAdminCheck($exportSnapshot===[$snapshot(),$pdo->query('SELECT * FROM form_entry_management ORDER BY entry_id,revision')->fetchAll()],
        'export has no mutations');
    $config['forms']['admin_manage_enabled']=false;
    file_put_contents($configFile,'<?php return '.var_export($config,true).';',LOCK_EX);
    $post($action,503);
    $post($export,503);
    $post($eventExport,503);
    formsAdminCheck($get($detail)['data']['management_enabled']===false,'read-only capability');
    $post(['action'=>'unknown'],422);
    formsAdminHttp($url.'?id=2147483647',422,$cookies[1],'POST',$action,$tokens[1]);
    $get($detail);
    $pdo->exec("UPDATE admins SET staff_role='admin' WHERE id=1");
    $get($detail,403);
    $post($export,403);
    $pdo->exec("UPDATE admins SET staff_role='owner' WHERE id=1");
    $config['forms']['privacy_approved']=false;
    file_put_contents($configFile,'<?php return '.var_export($config,true).';',LOCK_EX);
    $get($detail,503);
    $get($eventScope,503);
    $post($eventExport,503);
    $post($export,503);
    formsAdminCheck((int)$pdo->query('SELECT COUNT(*) FROM form_entries')->fetchColumn()===64
        && (int)$pdo->query('SELECT COUNT(*) FROM form_notification_intents')->fetchColumn()===64,'entry and intent counts preserved');
    $config['forms']['privacy_approved']=true;
    $config['forms']['admin_manage_enabled']=true;
    file_put_contents($configFile,'<?php return '.var_export($config,true).';',LOCK_EX);
    // 57 eligible existing rows + 943 additional = exactly 1000; then reject 1001.
    for ($i=65;$i<=1008;$i++) {
        $entry->execute([$id($i),'contact',2,$versions['contact2'],hash('sha256',$id($i),true),
            '{"message":"synthetic limit"}','2026-11-10 05:00:00','fixture','fixture-v1',
            'fixture-only','2099-12-01 00:00:00','received',null]);
        if ($i===1007) formsAdminCheck(count($post($export))===1001,'exact maximum accepted');
    }
    formsAdminCheck($post($export,422)['error']==='EXPORT_LIMIT_EXCEEDED','overflow explicit, not truncated');
    echo "BRVTAL_RSVP_INBOX_SCOPE_PASS: historical event list, count, cursor, export and guards.\n";
    echo "BRVTAL forms admin synthetic MariaDB and canonical HTTP auth passed.\n";
} finally {
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    if(is_dir($root)){
        $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach($iterator as $file){if($file->isDir()) rmdir($file->getPathname());else unlink($file->getPathname());}
        rmdir($root);
    }
    $server->exec('DROP DATABASE '.$name);
}
