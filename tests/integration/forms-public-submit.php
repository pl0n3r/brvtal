<?php
declare(strict_types=1);
// @brvtal-ci database
require_once __DIR__.'/../../config/form_entries.php';
require_once __DIR__.'/../../config/public_abuse_guard.php';
function submitCheck(bool $ok, string $why): void { if (!$ok) throw new RuntimeException($why); }
$prefix=(string)getenv('BRVTAL_TEST_DB_NAME');
submitCheck(getenv('BRVTAL_INTEGRATION_TESTS')==='1' && getenv('BRVTAL_TEST_DB_HOST')==='127.0.0.1'
    && preg_match('/\Abrvtal_test[a-zA-Z0-9_]*\z/D',$prefix) && strlen($prefix)<=40,'isolated DB');
$port=(int)(getenv('BRVTAL_TEST_DB_PORT') ?: 3306);
$user=(string)getenv('BRVTAL_TEST_DB_USER'); $pass=(string)getenv('BRVTAL_TEST_DB_PASS');
$dsn="mysql:host=127.0.0.1;port=$port;charset=utf8mb4";
$server=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$name=$prefix.'_submit_'.bin2hex(random_bytes(4));
$server->exec('CREATE DATABASE '.$name.' CHARACTER SET utf8mb4');
$root=sys_get_temp_dir().'/brvtal-submit-'.bin2hex(random_bytes(8)); $proc=null;
// Opaque stage codes let the private marked runner identify a failing phase without exposing child output.
$stage=40; $failure=0;
try {
    $db=new PDO($dsn.';dbname='.$name,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $db->exec("CREATE TABLE events (id INT UNSIGNED PRIMARY KEY,status VARCHAR(30),event_date DATETIME,
        published_at DATETIME NULL,visibility VARCHAR(20) NOT NULL DEFAULT 'public') ENGINE=InnoDB");
    foreach (range(1,11) as $event) $db->exec("INSERT INTO events VALUES ($event,'published',DATE_ADD(NOW(),INTERVAL 30 DAY),NULL,'public')");
    $db->exec("UPDATE events SET status='draft' WHERE id=4");
    $db->exec("UPDATE events SET visibility='private' WHERE id=6");
    $db->exec("UPDATE events SET visibility='unlisted',published_at=DATE_SUB(NOW(),INTERVAL 1 DAY) WHERE id IN (1,2,8,9,10,11)");
    $db->exec("UPDATE events SET published_at=DATE_ADD(NOW(),INTERVAL 1 DAY) WHERE id=8");
    $db->exec("UPDATE events SET status='cancelled' WHERE id=9");
    $db->exec("UPDATE events SET event_date=DATE_SUB(NOW(),INTERVAL 1 DAY) WHERE id=10");
    $db->exec("UPDATE events SET status='archived' WHERE id=11");
    // Minimal real editor schema, only in the disposable _submit_ database.
    $db->exec("ALTER TABLE events ADD title VARCHAR(180) NOT NULL DEFAULT 'Fixture', ADD slug VARCHAR(190) NOT NULL DEFAULT ''");
    $db->exec("CREATE TABLE admins (id INT UNSIGNED PRIMARY KEY, is_active TINYINT NOT NULL, credential_epoch INT NOT NULL,
        staff_role VARCHAR(30), name VARCHAR(120), email VARCHAR(190)) ENGINE=InnoDB");
    $db->exec("INSERT INTO admins VALUES (1,1,1,'owner','Fixture owner','owner@example.invalid'),
        (2,1,1,'admin','Fixture admin','admin@example.invalid'),(3,1,1,'superadmin','Fixture superadmin','super@example.invalid')");
    $db->exec("CREATE TABLE event_ticket_types (id INT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED,sort_order INT) ENGINE=InnoDB");
    $db->exec("CREATE TABLE event_artists (event_id INT UNSIGNED,artist_id INT UNSIGNED,lineup_order INT,role VARCHAR(80)) ENGINE=InnoDB");
    $db->exec("CREATE TABLE event_timetable_items (id INT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED,artist_id INT UNSIGNED,
        label VARCHAR(180),starts_at_utc DATETIME,ends_at_utc DATETIME,timezone VARCHAR(64),status VARCHAR(16),sort_order INT) ENGINE=InnoDB");
    require_once __DIR__.'/../../config/public_visibility.php';
    $unlisted=$db->query('SELECT * FROM events WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    submitCheck(brvtal_public_event_is_visible($unlisted) && !brvtal_public_event_is_listed($unlisted),
        'direct access does not enable discovery');
    foreach (['migration_forms_entries_01.sql','migration_forms_registry_01.sql','migration_forms_rsvp_01.sql','migration_admin_activity_01.sql'] as $file) {
        $sql=preg_replace('/^\h*--[^\r\n]*$/m','',(string)file_get_contents(__DIR__.'/../../database/'.$file));
        foreach(explode(';',$sql) as $stmt) if(trim($stmt)!=='') $db->exec($stmt);
    }
    $id=str_repeat('a',32); $other=str_repeat('b',32); $intent=str_repeat('c',32);
    $fields=[['id'=>'message','order'=>0,'label'=>'Mensaje','type'=>'text','required'=>true,'max_length'=>100],
        ['id'=>'consent_ok','order'=>1,'label'=>'Consentimiento','type'=>'consent','required'=>true,'purpose'=>'privacy','notice_version'=>'fixture-v1']];
    $policy=['notice_version'=>'fixture-v1','notice_text'=>'Aviso sintético','purpose_key'=>'fixture','retention_policy_key'=>'fixture','form_title'=>'Fixture'];
    foreach (['fixture'=>$id,'other'=>$other] as $form=>$public) {
        foreach ([1,2] as $version) {
            $json=json_encode(['form_key'=>$form,'version_number'=>$version,'fields'=>$fields],JSON_THROW_ON_ERROR);
            $digest=hash('sha256',$json,true);
            $db->prepare('INSERT INTO form_definition_versions VALUES (?,?,?,?,UTC_TIMESTAMP(6))')->execute([$form,$version,$digest,$json]);
            $db->prepare('INSERT INTO form_publication_policies VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(6))')
                ->execute([$form,$version,$digest,'fixture-v1',json_encode($policy), '{"actions":["form_entry_received"]}']);
        }
        $db->prepare("INSERT INTO form_definition_registry(form_key,public_id,slug,draft_json,state,published_version_number,created_at_utc,updated_at_utc)
            VALUES (?,UNHEX(?),?,'{}','active',1,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))")->execute([$form,$public,$form]);
    }
    $approved=['version_number'=>1,'notice_version'=>'fixture-v1','purpose_key'=>'fixture','retention_policy_key'=>'fixture','retention_days'=>3];
    $config=['app'=>['base_url'=>'https://forms.example.invalid'],'security'=>['csrf_key'=>str_repeat('fixture-hmac-',4)],
        'db'=>['host'=>'127.0.0.1','port'=>$port,'name'=>$name,'user'=>$user,'pass'=>$pass],
        'forms'=>['privacy_approved'=>true,'public_submit_enabled'=>true,'rsvp_fixture'=>true,'public_submit_policies'=>[$id=>$approved,$other=>$approved]]];
    mkdir($root,0700); foreach (['api','config'] as $dir) mkdir($root.'/'.$dir,0700);
    foreach (['api/forms.php','config/bootstrap.php','config/public_health.php','config/db_connect_recovery.php',
        'config/form_entries.php','config/form_schema.php','config/public_abuse_guard.php','config/public_contact.php','config/public_visibility.php',
        'config/password_rate_limit.php','config/rate_limit_store.php',
        'api/event-workflow.php','api/event-workflow-lib.php','api/content-validation.php','config/admin_auth.php',
        'config/admin_session_revalidation.php','config/admin_activity.php','config/artist_collective_lifecycle.php',
        'config/artist_collective_membership.php','config/indexnow.php','config/public_settings.php','config/public_routes.php',
        'config/event_lifecycle.php','config/media.php','config/form_definition_store.php'] as $file) submitCheck(copy(dirname(__DIR__,2).'/'.$file,$root.'/'.$file),'fixture copy');
    file_put_contents($root.'/config/config.php','<?php return '.var_export($config,true).';',LOCK_EX); chmod($root.'/config/config.php',0600);
    mkdir($root.'/sessions',0700);
    // Fixture-only session issuance, unavailable in the repository's real router.
    file_put_contents($root.'/router.php', <<<'PHP_WRAP'
    <?php
    $_SERVER['HTTPS']='on';
    $path=parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($path==='/fixture-login') {
        require __DIR__.'/config/admin_auth.php';
        $actor=(int)($_GET['actor']??0);
        if (!in_array($actor,[1,2,3],true)) json_response(['ok'=>false],403);
        brvtal_admin_login_session($actor);
        json_response(['csrf'=>brvtal_admin_csrf_token()]);
    }
    if ($path==='/api/event-workflow.php') {
        // This header exists only in the disposable fixture router. Override the
        // loaded config per request instead of rewriting a potentially cached file.
        if (($_SERVER['HTTP_X_FIXTURE_RSVP_DISABLED'] ?? '') === '1') {
            require_once __DIR__.'/config/bootstrap.php';
            $config['forms']['rsvp_fixture']=false;
        }
        require __DIR__.'/api/event-workflow.php';
    } else require __DIR__.'/api/forms.php';
    PHP_WRAP
    );
    $socket=stream_socket_server('tcp://127.0.0.1:0'); submitCheck(is_resource($socket),'socket');
    $address=stream_socket_get_name($socket,false); fclose($socket);
    $proc=proc_open([PHP_BINARY,'-d','sendmail_path=/bin/false','-d','session.save_path='.$root.'/sessions','-S',$address,$root.'/router.php'],
        [0=>['pipe','r'],1=>['file',$root.'/http.log','a'],2=>['file',$root.'/http.log','a']],$pipes);
    submitCheck(is_resource($proc),'HTTP fixture'); fclose($pipes[0]);
    for($i=0;$i<50;$i++){ $probe=@stream_socket_client('tcp://'.$address,$eno,$err,0.2); if(is_resource($probe)){fclose($probe);break;} usleep(100000); }
    submitCheck($i<50,'HTTP ready');
    $http=static function(string $method,string $public,int $version,string $key,int $status,string $raw='',array $extra=[],?string $event=null)use($address):array{
        $headers=array_replace(['Host'=>'forms.example.invalid','Origin'=>'https://forms.example.invalid','Content-Type'=>'application/json','Idempotency-Key'=>$key],$extra);
        $lines=[];foreach($headers as $h=>$value)$lines[]=$h.': '.$value;
        $body=file_get_contents('http://'.$address.'/api/forms.php?public_id='.$public.'&version='.$version.($event===null?'':'&event_id='.$event),false,
            stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$lines),'content'=>$raw,'ignore_errors'=>true,'timeout'=>10]]));
        $response=http_get_last_response_headers();
        submitCheck(preg_match('/^HTTP\/\S+ '.$status.' /',$response[0]??'')===1,'HTTP '.$status);
        if($status===429)submitCheck((bool)preg_grep('/^Retry-After: [1-9]/i',$response),'retry-after');
        return json_decode((string)$body,true,flags:JSON_THROW_ON_ERROR);
    };
    $payload='{"message":"Sintético","consent_ok":true}';
    $challenge=static function(string $key,int $at,?int $event=null)use($config,$id):array{
        $c=brvtal_public_abuse_challenge($config,'forms',$at,$id.'|1|'.$key.($event===null?'':'|rsvp|'.$event));
        preg_match('/^(\d+) \+ (\d+) = \?$/',$c['question'],$m);
        return ['X-Form-Captcha-Token'=>$c['captcha_token'],'X-Form-Captcha-Answer'=>(string)((int)$m[1]+(int)$m[2])];
    };
    $issued=$http('GET',$id,1,$intent,200)['data'];
    submitCheck(isset($issued['captcha_token'])&&!isset($issued['form_key']),'public challenge only');
    $h=$challenge($intent,time()-3);
    $http('POST',$id,1,$intent,403,$payload,$h+['Origin'=>'https://other.invalid']);
    $http('POST',$id,1,$intent,422,'{"message":"a","message":"b","consent_ok":true}',$h);
    foreach (['<script>alert(1)</script>','https://example.invalid','javascript:alert(1)'] as $bad) $http('POST',$id,1,$intent,422,json_encode(['message'=>$bad,'consent_ok'=>true],JSON_THROW_ON_ERROR),$h);
    $http('POST',$other,1,$intent,422,$payload,$h);
    $http('POST',$id,1,str_repeat('d',32),422,$payload,$h);
    $http('POST',$id,1,$intent,422,$payload,$challenge($intent,time()-601));
    $http('POST',$id,1,$intent,422,$payload,$h+['X-Form-Honeypot'=>'robot']);
    $http('POST',$id,1,$intent,413,str_repeat('a',65537),$h);
    submitCheck($http('POST',$id,1,$intent,200,$payload,$h)===['ok'=>true,'message'=>'FORM_RECEIVED'],'success no ID');
    $http('POST',$id,1,$intent,200,$payload,$h);
    $http('POST',$id,1,$intent,409,'{"message":"Otro","consent_ok":true}',$h);
    $worker= 'require $argv[1]; $c=require $argv[2]; $d=$c["db"]; $p=new PDO("mysql:host=127.0.0.1;port=".$d["port"].";dbname=".$d["name"],$d["user"],$d["pass"],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]); brvtalFormsSubmit($p,$c,$argv[3],1,$argv[4],$argv[5]);';
    $workers=[]; for($i=0;$i<2;$i++){$p=proc_open([PHP_BINARY,'-r',$worker,$root.'/config/form_entries.php',$root.'/config/config.php',$id,str_repeat('e',32),$payload],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes);submitCheck(is_resource($p),'worker');$workers[]=$p;}
    foreach($workers as $p)submitCheck(proc_close($p)===0,'concurrent same intent');
    $db->exec("CREATE TRIGGER submit_fail BEFORE INSERT ON form_notification_intents FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    $fail=str_repeat('f',32); $http('POST',$id,1,$fail,503,$payload,$challenge($fail,time()-3));
    $db->exec('DROP TRIGGER submit_fail');
    submitCheck((int)$db->query('SELECT COUNT(*) FROM form_entries')->fetchColumn()===2
        && (int)$db->query('SELECT COUNT(*) FROM form_notification_intents')->fetchColumn()===2,'atomic unique entry and intent');
    $link=$db->prepare('INSERT INTO event_rsvp_forms VALUES (?,UNHEX(?),?)');
    foreach ([1,2,3,4,6,8,9,10,11] as $event) $link->execute([$event,$id,$event===3?null:1]);
    $link->execute([5,$other,1]);
    // #2465: real registry, event scope and capacity; no writes during render.
    require_once __DIR__.'/../../config/public_seo.php';
    require_once __DIR__.'/../../config/public_page.php';
    $renderRsvp = static fn(int $event, ?array $settings=null): ?array =>
        brvtalPageEventRsvp($db, $settings ?? $config, $event);
    $renderShell = static function (?array $rsvp): string {
        $page=['entity'=>['id'=>1,'route_type'=>'events','slug'=>'rsvp-fixture','title'=>'Evento sintético',
            'description'=>'Confirmación sintética','status'=>'published'], 'facts'=>[], 'links'=>[],
            'related'=>[], 'record'=>['state'=>'active'], 'rsvp'=>$rsvp, 'degraded'=>false];
        $seo=['title'=>'Evento sintético','description'=>'Confirmación sintética','image'=>'',
            'canonical'=>'https://www.brvtal.com.co/events/rsvp-fixture','schema'=>[]];
        return brvtal_public_entity_page($page,$seo);
    };
    $available=$renderRsvp(1);
    submitCheck($available['state']==='active' && $available['form']['submit']['event_id']===1
        && $available['form']['submit']['id']===$id && $available['form']['submit']['version']===1,'unlisted approved scope');
    $public=$renderRsvp(3);
    submitCheck($public['state']==='active' && $public['form']['submit']['event_id']===3,'public scope');
    submitCheck($renderRsvp(5)['form']['submit']['id']===$other,'foreign form stays bound to own event');
    $generic=brvtal_page_form_resolve($db,$id,$config);
    submitCheck($generic!==null && !isset($generic['submit']),'RSVP cannot mount a generic submit spec');
    foreach ([4,6,8,9,10,11] as $denied) {
        submitCheck($renderRsvp($denied)===['state'=>'unavailable'],'noneligible event denies capture');
    }
    submitCheck($renderRsvp(7)===null && $renderRsvp(99)===null,'unconfigured event has no section');
    $offConfig=$config; $offConfig['forms']['rsvp_fixture']=false;
    submitCheck($renderRsvp(1,$offConfig)===null,'fixture off omits section');
    $offConfig=$config; $offConfig['forms']['public_submit_enabled']=false;
    submitCheck($renderRsvp(1,$offConfig)===null,'capture off omits section');
    $db->exec("UPDATE form_definition_registry SET state='disabled' WHERE form_key='fixture'");
    submitCheck($renderRsvp(1)===['state'=>'unavailable'],'unpublished reference unavailable');
    $db->exec("UPDATE form_definition_registry SET state='active',published_version_number=2 WHERE form_key='fixture'");
    submitCheck($renderRsvp(1)===['state'=>'unavailable'],'unapproved version unavailable');
    $db->exec("UPDATE form_definition_registry SET published_version_number=1 WHERE form_key='fixture'");
    $activeHtml=$renderShell($available);
    submitCheck(str_contains($activeHtml,'id="rsvp"') && str_contains($activeHtml,'data-public-form=')
        && str_contains($activeHtml,'&quot;event_id&quot;:1') && str_contains($activeHtml,'/js/public-forms.js')
        && str_contains($activeHtml,'/css/public-forms.css'),'event shell mounts scoped renderer and assets');
    $emptyHtml=$renderShell(null);
    submitCheck(!str_contains($emptyHtml,'id="rsvp"') && !str_contains($emptyHtml,'/js/public-forms.js'),'no empty section or assets');
    $unavailableHtml=$renderShell(['state'=>'unavailable']);
    submitCheck(str_contains($unavailableHtml,'Formulario no disponible.') && !str_contains($unavailableHtml,'data-public-form=')
        && !str_contains($unavailableHtml,'/js/public-forms.js'),'neutral unavailable without capture');
    submitCheck((int)$db->query('SELECT COUNT(*) FROM event_rsvp_entries')->fetchColumn()===0
        && (int)$db->query('SELECT COUNT(*) FROM form_entries')->fetchColumn()===2,'render does not persist');
    $rsvpKey=str_repeat('9',32);
    $http('GET',$id,1,$rsvpKey,409);
    $issued=$http('GET',$id,1,$rsvpKey,200,'',[],'1');
    submitCheck($issued['ok']===true && array_diff(array_keys($issued['data']),['captcha_token','question','expires_in'])===[],
        'unlisted challenge reveals no event or form details');
    submitCheck(preg_match('/^(\d+) \+ (\d+) = \?$/',$issued['data']['question'],$m)===1,'issued challenge');
    $rsvpHeaders=['X-Form-Captcha-Token'=>$issued['data']['captcha_token'],'X-Form-Captcha-Answer'=>(string)((int)$m[1]+(int)$m[2])];
    sleep(3); // Exercise the actual issued token, including minimum fill time.
    foreach ([4,6,8,9] as $denied) {
        submitCheck($http('GET',$id,1,$rsvpKey,409,'',[],(string)$denied)===
            ['ok'=>false,'error'=>'FORM_INTENT_CONFLICT'],'neutral unavailable event response');
    }
    $http('POST',$id,1,$rsvpKey,422,$payload,$rsvpHeaders,'2');
    $http('POST',$id,1,$rsvpKey,409,$payload,$challenge($rsvpKey,time()-3));
    submitCheck($http('POST',$id,1,$rsvpKey,200,$payload,$rsvpHeaders,'1')===
        ['ok'=>true,'message'=>'FORM_RECEIVED'],'unlisted receipt has no identifiers');
    submitCheck($http('POST',$id,1,$rsvpKey,200,$payload,$rsvpHeaders,'1')===
        ['ok'=>true,'message'=>'FORM_RECEIVED'],'unlisted replay after full');
    $full=$renderRsvp(1);
    $fullHtml=$renderShell($full);
    submitCheck($full===['state'=>'full'] && str_contains($fullHtml,'Cupo completo')
        && !str_contains($fullHtml,'data-public-form=') && !str_contains($fullHtml,'/js/public-forms.js'),'full event has no capture');
    submitCheck($renderRsvp(2)['state']==='active' && $renderRsvp(3)['state']==='active','capacity isolated by event');
    $fullKey=str_repeat('7',32);
    submitCheck($http('POST',$id,1,$fullKey,409,$payload,$challenge($fullKey,time()-3,1),'1')===
        ['ok'=>false,'error'=>'FORM_RSVP_FULL'],'unlisted full response');
    $http('POST',$id,1,$rsvpKey,409,'{"message":"Distinto","consent_ok":true}',$rsvpHeaders,'1');
    $http('GET',$id,1,$rsvpKey,422,'',[],'0');
    $count=static fn(string $table):int=>(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    $expect=static function(callable $fn,string $error):void{
        try {$fn();} catch (DomainException|RuntimeException $e) {
            submitCheck($e->getMessage()===$error,'expected '.$error);return;
        }
        throw new RuntimeException('missing rejection '.$error);
    };
    $submit=static fn(?int $event,?string $key=null)=>brvtalFormsSubmit($db,$config,$id,1,$key??$rsvpKey,$payload,$event);
    foreach ([4,5,6,7,8,9,10,11,99,null] as $event) $expect(fn()=>$submit($event),'FORM_INTENT_CONFLICT');
    $disabled=$config; $disabled['forms']['rsvp_fixture']=false;
    $expect(fn()=>brvtalFormsSubmit($db,$disabled,$id,1,$rsvpKey,$payload,1),'FORM_CAPTURE_UNAVAILABLE');
    $expect(fn()=>$submit(1,str_repeat('7',32)),'FORM_RSVP_FULL');
    submitCheck($count('event_rsvp_entries')===1&&$count('form_entries')===3&&$count('form_notification_intents')===3,'full, replay and bypass preserve counts');
    // Same form/key, separate event, separate digest and association.
    $submit(3); $submit(3); // Public event remains independently receivable.
    submitCheck($count('event_rsvp_entries')===2,'shared form isolated by event');
    $db->exec("CREATE TRIGGER rsvp_fail BEFORE INSERT ON event_rsvp_entries FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    try {$submit(3,str_repeat('6',32));throw new RuntimeException('expected association rollback');} catch(PDOException) {}
    $db->exec('DROP TRIGGER rsvp_fail');
    submitCheck($count('event_rsvp_entries')===2&&$count('form_entries')===4&&$count('form_notification_intents')===4,'association failure rolls back entry and intents');
    // Hold the event row so both independent processes are launched before the last slot opens.
    $db->beginTransaction(); $db->query('SELECT id FROM events WHERE id=2 FOR UPDATE')->fetchColumn();
    $code=str_replace('brvtalFormsSubmit($p,$c,$argv[3],1,$argv[4],$argv[5]);',
        'echo "ready\\n";flush();try{brvtalFormsSubmit($p,$c,$argv[3],1,$argv[4],$argv[5],2);}catch(DomainException $e){exit($e->getMessage()==="FORM_RSVP_FULL"?3:4);}', $worker);
    $race=[];
    try {
        foreach (['1','2'] as $digit) {
            $p=proc_open([PHP_BINARY,'-r',$code,$root.'/config/form_entries.php',$root.'/config/config.php',$id,str_repeat($digit,32),$payload],
                [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
            submitCheck(is_resource($p)&&trim(fgets($pipes[1]))==='ready','independent RSVP worker');
            $race[]=[$p,$pipes[1]];
        }
    } finally {$db->commit();}
    $results=[];foreach($race as [$p,$output]){fclose($output);$results[]=proc_close($p);} sort($results);
    submitCheck($results===[0,3]&&$count('event_rsvp_entries')===3&&$count('form_entries')===5&&$count('form_notification_intents')===5,'last slot concurrent, no orphan');
    // Exercise configuration through the service, not raw SQL; prior fixtures remain regression coverage.
    $read=static fn(int $event)=>brvtalFormsRsvpConfiguration($db,$config,$event);
    $write=static fn(int $event,string $form,?int $version,?int $capacity)=>brvtalFormsRsvpConfigure($db,$config,$event,$form,$version,$capacity);
    submitCheck($read(7)===null,'unconfigured event');
    $write(7,$other,1,null);
    submitCheck($read(7)===['public_id'=>$other,'capacity'=>null],'new link round-trip null');
    $write(7,$other,1,2);
    submitCheck($read(7)===['public_id'=>$other,'capacity'=>2],'positive capacity');
    $expect(fn()=>$write(7,$id,1,2),'FORM_INTENT_CONFLICT');
    $expect(fn()=>$write(7,$other,2,2),'FORM_VERSION_CONFLICT');
    $expect(fn()=>$write(99,$other,1,2),'FORM_INTENT_CONFLICT');
    $expect(fn()=>brvtalFormsRsvpConfiguration($db,$disabled,7),'FORM_CAPTURE_UNAVAILABLE');
    $expect(fn()=>brvtalFormsRsvpConfigure($db,$disabled,7,$other,1,2),'FORM_CAPTURE_UNAVAILABLE');
    try {$write(7,$other,1,0);throw new RuntimeException('invalid capacity accepted');} catch(InvalidArgumentException) {}
    $write(5,$other,null,null);
    submitCheck($read(5)===null,'unlink shared form');
    $expect(fn()=>$write(7,$other,null,null),'FORM_INTENT_CONFLICT');
    $expect(fn()=>brvtalFormsSubmit($db,$config,$other,1,str_repeat('8',32),$payload),'FORM_INTENT_CONFLICT');
    $write(1,$id,1,null);
    $submit(1,str_repeat('a',32));
    $expect(fn()=>$write(1,$id,1,1),'FORM_RSVP_FULL');
    submitCheck($read(1)['capacity']===null,'failed reduction preserves capacity');
    $write(1,$id,1,2);
    $expect(fn()=>$submit(1,str_repeat('b',32)),'FORM_RSVP_FULL');
    // Capacity reduction and submission race on an event with one confirmation and two slots.
    $write(2,$id,1,2);
    $reduce=str_replace('brvtalFormsSubmit($p,$c,$argv[3],1,$argv[4],$argv[5],2);',
        'brvtalFormsRsvpConfigure($p,$c,2,$argv[3],1,1);',$code);
    $db->beginTransaction(); $db->query('SELECT id FROM events WHERE id=2 FOR UPDATE')->fetchColumn();
    $race=[];
    try {
        foreach ([$reduce,$code] as $run) {
            $p=proc_open([PHP_BINARY,'-r',$run,$root.'/config/form_entries.php',$root.'/config/config.php',$id,str_repeat('b',32),$payload],
                [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>STDERR],$pipes);
            submitCheck(is_resource($p)&&trim(fgets($pipes[1]))==='ready','config/submit worker');
            $race[]=[$p,$pipes[1]];
        }
    } finally {$db->commit();}
    $results=[];foreach($race as [$p,$output]){fclose($output);$results[]=proc_close($p);}
    $confirmed=(int)$db->query('SELECT COUNT(*) FROM event_rsvp_entries WHERE event_id=2')->fetchColumn();
    submitCheck(($results===[0,3]&&$confirmed===1&&$read(2)['capacity']===1)
        || ($results===[3,0]&&$confirmed===2&&$read(2)['capacity']===2),'concurrent reduction cannot overbook');
    // Exercise actual HTTP, including the production auth/CSRF boundary and real persistence.
    $login=static function(int $actor)use($address):array{
        $raw=file_get_contents('http://'.$address.'/fixture-login?actor='.$actor);
        $headers=http_get_last_response_headers();
        $cookie=null;
        foreach($headers as $header) if(preg_match('/^Set-Cookie: (BRVTAL_ADMIN=[^;]+)/i',$header,$m)) $cookie=$m[1];
        $csrf=json_decode((string)$raw,true,flags:JSON_THROW_ON_ERROR)['csrf'];
        submitCheck(is_string($cookie)&&is_string($csrf)&&strlen($csrf)===64,'auth fixture session');
        return ['Cookie'=>$cookie,'X-CSRF-Token'=>$csrf];
    };
    $editor=static function(string $method,string $query,int $status,array $headers=[],array|string $data=[])use($address):array{
        $lines=['Content-Type: application/json'];
        foreach($headers as $key=>$value)$lines[]=$key.': '.$value;
        $raw=file_get_contents('http://'.$address.'/api/event-workflow.php?'.$query,false,
            stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$lines),
                'content'=>$method==='POST'?(is_string($data)?$data:json_encode($data,JSON_THROW_ON_ERROR)):'',
                'ignore_errors'=>true,'timeout'=>10]]));
        $response=http_get_last_response_headers();
        submitCheck(preg_match('/^HTTP\/\S+ '.$status.' /',$response[0]??'')===1,'editor HTTP '.$status.' got '.($response[0]??'none').' '.$raw);
        return json_decode((string)$raw,true,flags:JSON_THROW_ON_ERROR);
    };
    $stage=41;
    $owner=$login(1); $admin=$login(2); $super=$login(3);
    $get=static fn(int $event,int $status=200,?array $auth=null)=>$editor('GET','operation=rsvp&id='.$event,$status,$auth??$owner);
    $post=static fn(array|string $data,int $status=200,?array $auth=null)=>$editor('POST','operation=rsvp',$status,$auth??$owner,$data);
    $setup=['action'=>'configure','event_id'=>4,'public_id'=>$id,'version'=>1,'capacity'=>2];
    $stage=42;
    // Event 4 is already linked via the earlier public fixture, despite being draft.
    submitCheck($get(4)['data']===['public_id'=>$id,'capacity'=>1],'HTTP GET round-trip existing');
    submitCheck($get(4,200,$super)['data']===['public_id'=>$id,'capacity'=>1],'superadmin read');
    $stage=43;
    $get(4,401,[]); $get(4,403,$admin); $get(99,404);
    $post($setup,401,[]); $post($setup,403,$admin); $post($setup,419,['Cookie'=>$owner['Cookie']]);
    submitCheck($read(4)['capacity']===1,'denied requests do not mutate');
    $stage=44;
    submitCheck($post($setup)===['ok'=>true]&&$get(4)['data']===['public_id'=>$id,'capacity'=>2],'HTTP configure and reread');
    $post($setup,200,$super);
    $stage=45;
    foreach ([0,-1,'2',true,[],4294967296] as $bad) $post(array_replace($setup,['capacity'=>$bad]),422);
    $post(array_replace($setup,['event_id'=>1,'capacity'=>1]),409);
    $post(array_replace($setup,['version'=>2]),409);
    $post(array_replace($setup,['public_id'=>$other]),409);
    $db->exec("UPDATE form_definition_registry SET state='disabled' WHERE form_key='fixture'");
    try {
        submitCheck($post(array_replace($setup,['capacity'=>3]),409)===['ok'=>false,'error'=>'FORM_VERSION_CONFLICT'],
            'HTTP unpublished form rejects configuration');
        submitCheck($read(4)===['public_id'=>$id,'capacity'=>2],'unpublished reference preserves configuration');
    } finally {
        $db->exec("UPDATE form_definition_registry SET state='active' WHERE form_key='fixture'");
    }
    $post($setup+['event'=>['id'=>4]],422);
    $post(substr(json_encode($setup,JSON_THROW_ON_ERROR),0,-1).',"capacity":3}',422);
    submitCheck($read(4)['capacity']===2,'negative requests preserve configuration');
    $stage=46;
    $normal=$editor('GET','id=4',200,$admin);
    submitCheck(array_keys($normal['data'])===['event','ticket_types','lineup','timetable'],'ordinary GET contract unchanged');
    $normal=$editor('POST','',200,$owner,['event'=>['id'=>4,'title'=>'Updated fixture']]);
    submitCheck($normal['data']['event']['title']==='Updated fixture'&&$get(4)['data']['capacity']===2,'ordinary save isolated from RSVP');
    $stage=47;
    $off=$owner+['X-Fixture-Rsvp-Disabled'=>'1'];
    $get(4,403,$off); $post($setup,403,$off);
    $editor('GET','id=4',200,$admin+['X-Fixture-Rsvp-Disabled'=>'1']);
    submitCheck($get(4)['data']['capacity']===2,'guard off is request-local and cannot mutate');
    $stage=48;
    $db->exec('UPDATE admins SET credential_epoch=2 WHERE id=3');
    $post($setup,401,$super);
    $stage=49;
    $beforeUnlink=[$count('event_rsvp_entries'),$count('form_entries'),$count('form_notification_intents')];
    $unlink=array_replace($setup,['action'=>'unlink','version'=>null,'capacity'=>null]);
    $post($unlink); $post($unlink,409);
    submitCheck($get(4)['data']===null&&$beforeUnlink===[$count('event_rsvp_entries'),$count('form_entries'),$count('form_notification_intents')],
        'explicit unlink preserves history and safe replay');
    // Restore the original fixture link for the existing service unlink regression below.
    $post($setup);
    echo "BRVTAL_RSVP_EDITOR_HTTP_PASS: session, role, CSRF, configuration, replay, guard, ordinary editor and unlink\n";
    $stage=50;
    $history=$count('event_rsvp_entries'); $entries=$count('form_entries'); $intents=$count('form_notification_intents');
    foreach ([1,2,3,4,6,8,9,10,11] as $event) $write($event,$id,null,null);
    submitCheck($read(1)===null&&$count('event_rsvp_entries')===$history&&$count('form_entries')===$entries
        &&$count('form_notification_intents')===$intents,'unlink last historically used form retains all history');
    $expect(fn()=>$submit(1,str_repeat('d',32)),'FORM_INTENT_CONFLICT');
    $expect(fn()=>$submit(null,str_repeat('d',32)),'FORM_INTENT_CONFLICT');
    submitCheck(!isset(brvtal_page_form_resolve($db,$id,$config)['submit']),'history prevents generic capture after unlink');
    echo "BRVTAL_RSVP_RENDER_PASS: scoped public/unlisted, full, unavailable, guard, assets and generic fence\n";
    echo "BRVTAL_RSVP_CONFIG_PASS: round-trip, guard, publication, reduction, concurrent submit and history\n";
    $db->exec("UPDATE form_definition_registry SET published_version_number=2 WHERE form_key='fixture'");
    $http('POST',$id,1,$intent,409,$payload,$h); $http('GET',$id,2,$intent,503);
    $db->exec("UPDATE form_definition_registry SET state='disabled' WHERE form_key='fixture'");
    $http('POST',$id,1,$intent,409,$payload,$h);
    $limited=false;for($i=0;$i<40;$i++){ $rate=brvtalFormsRate($config,$id,$root.'/burst.json',1800000000);if(!$rate['allowed']){$limited=true;submitCheck($rate['retry_after']>0,'rate retry');break;} }
    submitCheck($limited&&!brvtalFormsCaptureEnabled([]),'burst and default off');
    echo "BRVTAL_RSVP_UNLISTED_PASS: HTTP challenge, receipt, replay, full, negatives, no discovery and concurrent last slot\n";
    echo "BRVTAL_MARKED_DATABASE_PASS: forms-public-submit.php\n";
} catch (Throwable $error) {
    $failure=$stage;
    fwrite(STDERR, 'Synthetic RSVP fixture stage '.$stage.' failed: '.$error::class."\n");
} finally {
    if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}
    $server->exec('DROP DATABASE '.$name);
    if(is_dir($root))exec('rm -rf -- '.escapeshellarg($root));
}
if ($failure!==0) exit($failure);
