<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/ticketing_mail_events.php';
require_once __DIR__ . '/../../api/ticketing/webhook-resend.php';
function mail_t11_assert(bool $ok,string $case): void {
    if (!$ok) throw new RuntimeException('T11 FAILED: '.$case);
}
putenv('BRVTAL_TICKET_MAIL_TESTING=1');putenv('BRVTAL_TICKET_MAIL_WEBHOOK_ENABLED=1');
$secret='whsec_'.base64_encode(str_repeat('s',32));$now=time();
$sign=static function(string $id,string $raw,int $stamp): array {
    $key=str_repeat('s',32);
    return ['svix-id'=>$id,'svix-timestamp'=>(string)$stamp,
        'svix-signature'=>'v1,'.base64_encode(hash_hmac('sha256',$id.'.'.$stamp.'.'.$raw,$key,true))];
};
$raw=json_encode(['type'=>'email.delivered','created_at'=>gmdate('c',$now-10),
    'data'=>['email_id'=>'synthetic-email-1','to'=>['buyer@example.test']]],JSON_THROW_ON_ERROR);
$headers=$sign('msg_synthetic_1',$raw,$now);
mail_t11_assert(brvtal_mail_webhook_verify($raw,$headers,$secret,$now),'HMAC');
mail_t11_assert(!brvtal_mail_webhook_verify($raw.' ',$headers,$secret,$now),'tampered');
mail_t11_assert(!brvtal_mail_webhook_verify($raw,$headers,'',$now),'missing secret');
mail_t11_assert(!brvtal_mail_webhook_verify($raw,$sign('msg_old',$raw,$now-600),$secret,$now),'replay');
if (getenv('BRVTAL_INTEGRATION_TESTS')!=='1') {
    echo "BRVTAL ticket-mail-history signature fixtures OK; MariaDB skipped.\n";exit(0);
}
$base=(string)getenv('BRVTAL_TEST_DB_NAME');
mail_t11_assert((bool)preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D',$base),'DB namespace');
$host=(string)(getenv('BRVTAL_TEST_DB_HOST')?:'127.0.0.1');
$port=(int)(getenv('BRVTAL_TEST_DB_PORT')?:3306);$user=(string)(getenv('BRVTAL_TEST_DB_USER')?:'root');
$pass=(string)(getenv('BRVTAL_TEST_DB_PASS')?:'');$dbName=$base.'_t11_'.bin2hex(random_bytes(4));
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO('mysql:host='.$host.';port='.$port.';charset=utf8mb4',$user,$pass,$opts);
$server->exec('CREATE DATABASE '.$dbName.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static function () use($server,$dbName): void {
    try {$server->exec('DROP DATABASE IF EXISTS '.$dbName);} catch (Throwable) {}
});
$pdo=new PDO('mysql:host='.$host.';port='.$port.';dbname='.$dbName.';charset=utf8mb4',$user,$pass,$opts);
$pdo->exec((string)file_get_contents(__DIR__.'/../../database/migration_ticketing_mail_outbox_01.sql'));
$schema=(string)file_get_contents(__DIR__.'/../../database/migration_ticketing_mail_history_01.sql');
foreach (preg_split('/;\s*(?=CREATE|$)/i',$schema) ?: [] as $statement) {
    if (trim($statement)!=='') $pdo->exec($statement);
}

/* Small, synthetic staff fixture. No production staff records are used. */
$pdo->exec('CREATE TABLE admins (
    id INT PRIMARY KEY, staff_role VARCHAR(32) NOT NULL,
    is_active TINYINT NOT NULL, credential_epoch INT NOT NULL DEFAULT 1
)');
$pdo->exec("INSERT INTO admins (id,staff_role,is_active,credential_epoch) VALUES
    (1,'admin',1,1),(2,'owner',1,1),(3,'door',1,1),
    (4,'admin',0,1),(5,'unexpected_role',1,1)");

$pdo->exec("INSERT INTO ticket_mail_outbox (message_key,payload_hash,related_ref,recipient_email,subject,body_text,provider_message_id,state)
 VALUES ('test:mail:1',REPEAT('a',64),'entry:1','buyer@example.test','Test','Synthetic','synthetic-email-1','accepted')");
$id=brvtal_mail_history_record($pdo,1,['event_id'=>5,'buyer_id'=>6,'order_id'=>7,'ticket_id'=>8]);
mail_t11_assert($id===brvtal_mail_history_record($pdo,1),'idempotent');
foreach (['event_id'=>5,'buyer_id'=>6,'order_id'=>7,'ticket_id'=>8] as $key=>$val) {
    mail_t11_assert(count(brvtal_mail_history_list($pdo,[$key=>$val],1))===1,$key);
    mail_t11_assert(count(brvtal_mail_history_list($pdo,[$key=>$val],2))===1,'owner '.$key);
}
foreach ([3,4,5,999] as $unauthorized) {
    try {
        brvtal_mail_history_list($pdo,['event_id'=>5],$unauthorized);
        mail_t11_assert(false,'no mail grant '.$unauthorized);
    } catch (DomainException $e) {
        mail_t11_assert($e->getMessage()==='MAIL_FORBIDDEN','mail permission '.$unauthorized);
    }
}
$pdo->prepare("UPDATE admins SET is_active=0 WHERE id=1")->execute();
try {brvtal_mail_history_list($pdo,['event_id'=>5],1);mail_t11_assert(false,'revoked admin');}
catch (DomainException $e) {mail_t11_assert($e->getMessage()==='MAIL_FORBIDDEN','revoked access');}
$pdo->prepare("UPDATE admins SET is_active=1 WHERE id=1")->execute();
try {brvtal_mail_history_list($pdo,['event_id'=>5],0);mail_t11_assert(false,'public leak');}
catch(RuntimeException $e){mail_t11_assert($e->getMessage()==='MAIL_ADMIN_REQUIRED','admin gate');}
mail_t11_assert((string)$pdo->query('SELECT delivery_state FROM ticket_mail_history')->fetchColumn()==='accepted','accepted != delivered');
mail_t11_assert(brvtal_mail_webhook_process($pdo,$raw,$headers,$secret,$now)===200,'delivered');
mail_t11_assert(brvtal_mail_webhook_process($pdo,$raw,$headers,$secret,$now)===200,'duplicate');
mail_t11_assert((int)$pdo->query('SELECT COUNT(*) FROM ticket_mail_provider_events')->fetchColumn()===1,'dedup');
$old=json_encode(['type'=>'email.sent','created_at'=>gmdate('c',$now-60),
    'data'=>['email_id'=>'synthetic-email-1']],JSON_THROW_ON_ERROR);
mail_t11_assert(brvtal_mail_webhook_process($pdo,$old,$sign('msg_old_sent',$old,$now),$secret,$now)===200,'out of order');
mail_t11_assert((string)$pdo->query('SELECT delivery_state FROM ticket_mail_history')->fetchColumn()==='delivered','no downgrade');

$later=json_encode(['type'=>'email.sent','created_at'=>gmdate('c',$now+10),
    'data'=>['email_id'=>'synthetic-email-1']],JSON_THROW_ON_ERROR);
mail_t11_assert(brvtal_mail_webhook_process($pdo,$later,$sign('msg_later_sent',$later,$now),$secret,$now)===200,
    'later sent event');
mail_t11_assert((string)$pdo->query('SELECT delivery_state FROM ticket_mail_history')->fetchColumn()==='delivered',
    'later sent must not downgrade delivered');

$orphan=json_encode(['type'=>'email.bounced','created_at'=>gmdate('c',$now),
    'data'=>['email_id'=>'synthetic-email-2']],JSON_THROW_ON_ERROR);
mail_t11_assert(brvtal_mail_webhook_process($pdo,$orphan,$sign('msg_orphan',$orphan,$now),$secret,$now)===200,'orphan');
$pdo->exec("INSERT INTO ticket_mail_outbox (message_key,payload_hash,related_ref,recipient_email,subject,body_text,provider_message_id,state)
 VALUES ('test:mail:2',REPEAT('b',64),'entry:2','other@example.test','Test','Synthetic','synthetic-email-2','accepted')");
$id2=brvtal_mail_history_record($pdo,2);
$q=$pdo->prepare('SELECT delivery_state FROM ticket_mail_history WHERE id=?');$q->execute([$id2]);
mail_t11_assert((string)$q->fetchColumn()==='bounced','orphan reconciled');
$pdo->prepare('UPDATE ticket_mail_history SET retention_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 DAY) WHERE id=?')->execute([$id]);
mail_t11_assert(brvtal_mail_history_redact_expired($pdo)===1,'retention');
mail_t11_assert(count(brvtal_mail_history_list($pdo,['event_id'=>5],1))===1,'non-PII history preserved');
// A queued record must bind the provider ID when Resend accepts it later.
$pdo->exec("INSERT INTO ticket_mail_outbox (message_key,payload_hash,related_ref,recipient_email,subject,body_text,state)
 VALUES ('test:mail:3',REPEAT('c',64),'entry:3','third@example.test','Test','Synthetic','queued')");
$id3=brvtal_mail_history_record($pdo,3,['order_id'=>11]);
$pdo->exec("UPDATE ticket_mail_outbox SET provider_message_id='synthetic-email-3',state='accepted'
 WHERE message_key='test:mail:3'");
mail_t11_assert($id3===brvtal_mail_history_record($pdo,3,['order_id'=>11]),'backfill stable');
$bind=$pdo->prepare('SELECT resend_email_id,delivery_state FROM ticket_mail_history WHERE id=?');
$bind->execute([$id3]);$bound=$bind->fetch(PDO::FETCH_ASSOC);
mail_t11_assert($bound['resend_email_id']==='synthetic-email-3'
    && $bound['delivery_state']==='accepted','queued upgraded to accepted');
$delivered=json_encode(['type'=>'email.delivered','created_at'=>gmdate('c',$now),
    'data'=>['email_id'=>'synthetic-email-3']],JSON_THROW_ON_ERROR);
mail_t11_assert(brvtal_mail_webhook_process($pdo,$delivered,$sign('msg_upgraded',$delivered,$now),$secret,$now)===200,
    'upgraded delivered');
$bind->execute([$id3]);$bound=$bind->fetch(PDO::FETCH_ASSOC);
mail_t11_assert($bound['delivery_state']==='delivered','upgrade receipt persisted');
// #1998: the authenticated whsec_ signature + privacy gate suffice;
// the legacy operational toggle is no longer a separate veto.
putenv('BRVTAL_TICKET_MAIL_WEBHOOK_ENABLED=0');
mail_t11_assert(brvtal_mail_webhook_process($pdo,$raw,$headers,$secret,$now)===200,
    'signed webhook accepted without undocumented flag');
mail_t11_assert((int)$pdo->query('SELECT COUNT(*) FROM ticket_mail_provider_events')->fetchColumn()===5,
    'legacy flag off does not duplicate the signed provider receipt');
putenv('BRVTAL_TICKET_MAIL_TESTING=0');
putenv('BRVTAL_TICKET_MAIL_PRIVACY_APPROVED=0');
mail_t11_assert(brvtal_mail_webhook_process($pdo,$raw,$headers,$secret,$now)===503,
    'privacy gate still denies signed webhook without approval');
try {brvtal_mail_history_record($pdo,1);mail_t11_assert(false,'privacy denied');}
catch (RuntimeException $e) {mail_t11_assert($e->getMessage()==='MAIL_PRIVACY_NOT_APPROVED','privacy gate');}


// #2107: real HTTP boundary in an isolated localhost PHP server + disposable MariaDB.
// It runs within the existing T11 database gate, without any provider or production account.
putenv('BRVTAL_TICKET_MAIL_TESTING=1');
putenv('BRVTAL_TICKET_MAIL_WEBHOOK_SECRET='.$secret);
// #2439: local processing evidence is an additive, read-only projection.
$localFixtures=[
    'suppressed'=>'recipient_not_allowlisted','queued'=>null,'retry'=>'provider_5xx','sending'=>null,
    'failed'=>'provider_rejected',
    'uncertain'=>'receipt_unknown','accepted'=>null,
    'unknown_code'=>'private_error@example.test',
    'missing'=>null,'mismatch'=>'recipient_not_allowlisted','provider_mismatch'=>null,
    'future'=>null,'invalid_state'=>null,
];
$localIds=[];
$insertLocal=$pdo->prepare("INSERT INTO ticket_mail_outbox
    (message_key,payload_hash,related_ref,recipient_email,subject,body_text,state,last_error_code,provider_message_id)
    VALUES (?,REPEAT('d',64),'entry:50','private-fixture@example.test','PRIVATE_SUBJECT','PRIVATE_BODY',?,?,?)");
foreach ($localFixtures as $name=>$reason) {
    $state=match($name) {
        'unknown_code'=>'failed','missing','mismatch','future','suppressed'=>'queued',
        'provider_mismatch'=>'accepted','invalid_state'=>'unrecognized',default=>$name,
    };
    $provider=match($name) {'uncertain'=>'synthetic-late-2439','accepted'=>'synthetic-accepted-2439',
        'provider_mismatch'=>'synthetic-old-2439',default=>null};
    $insertLocal->execute(['fixture:2439:'.$name,$state,$name==='suppressed'?null:$reason,$provider]);
    $outbox=(int)$pdo->lastInsertId();
    $localIds[$name]=brvtal_mail_history_record($pdo,$outbox,['event_id'=>50,'buyer_id'=>60,'order_id'=>70,'ticket_id'=>80]);
    if ($name==='suppressed') {
        require_once __DIR__.'/../../config/ticketing_mail_outbox.php';
        $hadConfig=array_key_exists('config',$GLOBALS);$savedConfig=$GLOBALS['config']??null;
        $GLOBALS['config']=['ticketing'=>['mail'=>['testing'=>'1','mode'=>'test','test_recipients'=>'allowed@example.test']]];
        $transportCalls=0;
        try {
            $transport=static function () use (&$transportCalls): array {
                ++$transportCalls;return ['status'=>503,'body'=>'{}'];
            };
            mail_t11_assert(brvtal_ticket_mail_deliver_one($pdo,$transport)==='suppressed'
                && $transportCalls===0,'actual local denial never reaches transport');
        } finally {
            if ($hadConfig) $GLOBALS['config']=$savedConfig;
            else unset($GLOBALS['config']);
        }
    }
    if ($name==='missing') $pdo->prepare('DELETE FROM ticket_mail_outbox WHERE id=?')->execute([$outbox]);
    if ($name==='mismatch') {
        // Same key on another ID must not match; case-only mismatch on the old ID must not match either.
        $pdo->prepare('UPDATE ticket_mail_outbox SET message_key=? WHERE id=?')->execute(['Fixture:2439:mismatch',$outbox]);
        $insertLocal->execute(['fixture:2439:mismatch','suppressed','recipient_not_allowlisted',null]);
    }
    if ($name==='provider_mismatch') $pdo->prepare('UPDATE ticket_mail_outbox SET provider_message_id=? WHERE id=?')
        ->execute(['synthetic-other-2439',$outbox]);
    $pdo->prepare('UPDATE ticket_mail_outbox SET updated_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ? SECOND) WHERE id=?')
        ->execute([$name==='future'?300:-120,$outbox]);
}
$late=json_encode(['type'=>'email.delivered','created_at'=>gmdate('c',$now),
    'data'=>['email_id'=>'synthetic-late-2439']],JSON_THROW_ON_ERROR);
mail_t11_assert(brvtal_mail_webhook_process($pdo,$late,$sign('msg_late_2439',$late,$now),$secret,$now)===200,'late receipt');
$snapshot=static function () use ($pdo): string {
    $rows=[];
    foreach (['ticket_mail_outbox','ticket_mail_history','ticket_mail_provider_events'] as $table) {
        $rows[]=$pdo->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }
    return hash('sha256',serialize($rows));
};
$beforeLocalReads=$snapshot();
$localRows=brvtal_mail_history_list($pdo,['event_id'=>50],1);
$byId=array_column($localRows,null,'id');
mail_t11_assert(count($byId)===count($localFixtures),'left join retains all history rows');
foreach ($localFixtures as $name=>$reason) {
    $row=$byId[$localIds[$name]];
    $expected=match($name) {
        'unknown_code'=>'failed','future'=>'queued',
        'missing','mismatch','provider_mismatch','invalid_state'=>'unknown',default=>$name,
    };
    mail_t11_assert($row['local_state']===$expected,'local state '.$name);
    mail_t11_assert($row['local_reason']===($expected==='unknown'||$name==='unknown_code'?null:$reason),'safe reason '.$name);
    $age=$row['local_age_seconds'];
    mail_t11_assert($expected==='unknown'||$name==='future' ? $age===null : is_int($age)&&$age>=120,'age '.$name);
    mail_t11_assert(!array_key_exists('recipient_email',$row)&&!array_key_exists('body_text',$row)
        &&!array_key_exists('subject',$row)&&!array_key_exists('last_error_code',$row)
        &&!array_key_exists('provider_message_id',$row)&&!array_key_exists('recipient_digest',$row),'no extra PII '.$name);
}
mail_t11_assert($byId[$localIds['suppressed']]['delivery_state']==='queued'
    && $byId[$localIds['suppressed']]['resend_email_id']===null,'local suppression without delivery');
mail_t11_assert($byId[$localIds['accepted']]['delivery_state']==='accepted','accepted not delivered');
mail_t11_assert($byId[$localIds['uncertain']]['delivery_state']==='delivered'
    && $byId[$localIds['uncertain']]['resend_email_id']==='synthetic-late-2439','late receipt independent of uncertainty');
foreach (['event_id'=>50,'buyer_id'=>60,'order_id'=>70,'ticket_id'=>80] as $filter=>$value) {
    $first=brvtal_mail_history_list($pdo,[$filter=>$value,'limit'=>2],2);
    $second=brvtal_mail_history_list($pdo,[$filter=>$value,'limit'=>2,'before_id'=>(int)$first[1]['id']],2);
    mail_t11_assert(array_column([...$first,...$second],'id')===array_slice(array_column($localRows,'id'),0,4),'cursor '.$filter);
}
mail_t11_assert($snapshot()===$beforeLocalReads,'projection does not mutate history, outbox or receipts');
$httpDir=sys_get_temp_dir().'/brvtal-mail-history-http-'.bin2hex(random_bytes(6));
mail_t11_assert(mkdir($httpDir,0700),'create isolated HTTP fixture');
$fixtureConfig=$httpDir.'/config.php';
$routerFile=$httpDir.'/router.php';
$serverLog=$httpDir.'/php.log';
$root=realpath(__DIR__.'/../..');
mail_t11_assert(is_string($root),'locate web root');
$configData=[
    'app'=>['timezone'=>'UTC','base_url'=>'http://127.0.0.1'],
    'db'=>['host'=>$host,'port'=>$port,'name'=>$dbName,
        'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],
    'security'=>['session_name'=>'BRVTAL_T11_HTTP','csrf_key'=>'synthetic-only'],
];
file_put_contents($fixtureConfig,'<?php return '.var_export($configData,true).';');
$router=<<<'T11_ROUTER'
<?php
declare(strict_types=1);
define('BRVTAL_SENTRY_TESTING',true);
$GLOBALS['brvtalBootstrapConfigPath']=__T11_CONFIG__;
if (parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)==='/__t11_ready') {
    echo 'ready';
    return;
}
if (parse_url((string)($_SERVER['REQUEST_URI']??''),PHP_URL_PATH)==='/__t11_login') {
    require_once __T11_AUTH__;
    brvtal_admin_session_start();
    $_SESSION['admin_id']=(int)($_GET['id']??0);
    $_SESSION['credential_epoch']=1;
    $_SESSION['issued_at']=time();
    $_SESSION['last_activity']=time();
    header('Cache-Control: no-store');
    echo 'ready';
    return;
}
$_SERVER['SCRIPT_FILENAME']=__T11_ENDPOINT__;
require __T11_ENDPOINT__;
T11_ROUTER;
$router=str_replace(['__T11_CONFIG__','__T11_AUTH__','__T11_ENDPOINT__'],
    [var_export($fixtureConfig,true),
     var_export($root.'/config/admin_auth.php',true),
     var_export($root.'/api/ticketing/webhook-resend.php',true)],$router);
file_put_contents($routerFile,$router);
$listener=stream_socket_server('tcp://127.0.0.1:0',$portError,$portMessage);
mail_t11_assert($listener!==false,'reserve loopback port');
$listenAddress=stream_socket_get_name($listener,false);
$httpPort=(int)substr((string)strrchr($listenAddress,':'),1);
fclose($listener);
mail_t11_assert($httpPort>0,'loopback port');
$server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$httpPort,'-t',$root,$routerFile],
    [['pipe','r'],['file',$serverLog,'a'],['file',$serverLog,'a']],$serverPipes);
mail_t11_assert(is_resource($server),'start isolated server');
fclose($serverPipes[0]);
try {
    $origin='http://127.0.0.1:'.$httpPort;
    $ready=false;
    for ($attempt=0;$attempt<40;$attempt++) {
        if (@file_get_contents($origin.'/__t11_ready')==='ready') {$ready=true;break;}
        usleep(100000);
    }
    mail_t11_assert($ready,'local HTTP server ready');
    $request=static function (string $method,string $url,array $headers=[],string $body=''): array {
        $opts=['http'=>['method'=>$method,'ignore_errors'=>true,'timeout'=>8,
            'header'=>implode("\r\n",$headers),'content'=>$body]];
        $response=file_get_contents($url,false,stream_context_create($opts));
        $responseHeaders=http_get_last_response_headers()??[];
        mail_t11_assert($response!==false && count($responseHeaders)>0,'HTTP transport');
        preg_match('/^HTTP\/[0-9.]+ ([0-9]{3})/',(string)$responseHeaders[0],$match);
        return [(int)($match[1]??0),(string)$response,$responseHeaders];
    };
    $historyUrl=$origin.'/api/ticketing/webhook-resend.php?event_id=5';
    [$status,$body]=$request('GET',$historyUrl);
    mail_t11_assert($status===401 && !str_contains($body,'"items"'),'HTTP anonymous denied');
    foreach ([3=>403,4=>401,5=>403] as $roleId=>$expectedStatus) {
        [$loginStatus,$loginBody,$loginHeaders]=$request('GET',$origin.'/__t11_login?id='.$roleId);
        mail_t11_assert($loginStatus===200 && $loginBody==='ready','HTTP login '.$roleId);
        $cookie='';
        foreach ($loginHeaders as $header) {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i',$header,$cookieMatch)) {
                $cookie=$cookieMatch[1];
            }
        }
        mail_t11_assert($cookie!=='','session cookie '.$roleId);
        [$status,$body]=$request('GET',$historyUrl,['Cookie: '.$cookie]);
        mail_t11_assert($status===$expectedStatus && !str_contains($body,'"items"'),
            'HTTP staff denial '.$roleId);
    }
    foreach ([1,2] as $authorizedId) {
        [$loginStatus,$loginBody,$loginHeaders]=$request('GET',$origin.'/__t11_login?id='.$authorizedId);
        mail_t11_assert($loginStatus===200,'HTTP authorized login '.$authorizedId);
        $cookie='';
        foreach ($loginHeaders as $header) {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i',$header,$cookieMatch)) $cookie=$cookieMatch[1];
        }
        mail_t11_assert($cookie!=='','authorized cookie');
        [$status,$body,$headers]=$request('GET',$historyUrl,['Cookie: '.$cookie]);
        $json=json_decode($body,true);
        mail_t11_assert($status===200 && is_array($json) && ($json['ok']??false)
            && count($json['items']??[])===1,'HTTP allowed mail '.$authorizedId);
        mail_t11_assert(!array_key_exists('recipient_digest',$json['items'][0])
            && !array_key_exists('body_text',$json['items'][0]),'HTTP projected fields');
        mail_t11_assert((bool)array_filter($headers,
            static fn($h)=>stripos($h,'Cache-Control: no-store')===0),'HTTP no-store');
        [$invalidStatus]=$request('GET',$origin.'/api/ticketing/webhook-resend.php?event_id=invalid',
            ['Cookie: '.$cookie]);
        mail_t11_assert($invalidStatus===422,'HTTP filter check');
        [$localStatus,$localBody]=$request('GET',$origin.'/api/ticketing/webhook-resend.php?event_id=50',
            ['Cookie: '.$cookie]);
        $httpItems=json_decode($localBody,true,flags:JSON_THROW_ON_ERROR)['items']??[];
        $httpById=array_column($httpItems,null,'id');
        mail_t11_assert($localStatus===200 && count($httpById)===count($localFixtures)
            && $httpById[$localIds['suppressed']]['local_state']==='suppressed'
            && $httpById[$localIds['uncertain']]['delivery_state']==='delivered'
            && $httpById[$localIds['mismatch']]['local_state']==='unknown','HTTP local projection');
        foreach (['PRIVATE_BODY','PRIVATE_SUBJECT','private-fixture@example.test','private_error@example.test'] as $secretMarker)
            mail_t11_assert(!str_contains($localBody,$secretMarker),'HTTP no raw local data');
        mail_t11_assert($snapshot()===$beforeLocalReads,'HTTP GET is read-only');
        $pdo->prepare("UPDATE admins SET staff_role='door' WHERE id=?")->execute([$authorizedId]);
        [$denied,$deniedBody]=$request('GET',$origin.'/api/ticketing/webhook-resend.php?event_id=50',
            ['Cookie: '.$cookie]);
        mail_t11_assert($denied===403&&!str_contains($deniedBody,'"items"'),'HTTP role revoked');
        $pdo->prepare('UPDATE admins SET staff_role=? WHERE id=?')->execute([$authorizedId===1?'admin':'owner',$authorizedId]);
    }
    $httpRaw=json_encode(['type'=>'email.delivered','created_at'=>gmdate('c',$now),
        'data'=>['email_id'=>'synthetic-http-2107','to'=>['safe@example.test']]],
        JSON_THROW_ON_ERROR);
    $beforeEvents=(int)$pdo->query('SELECT COUNT(*) FROM ticket_mail_provider_events')->fetchColumn();
    $httpHeaders=$sign('msg_http_2107',$httpRaw,$now);
    $headLines=['Content-Type: application/json'];
    foreach ($httpHeaders as $key=>$value) $headLines[]=$key.': '.$value;
    [$postStatus]=$request('POST',$origin.'/api/ticketing/webhook-resend.php',$headLines,$httpRaw);
    mail_t11_assert($postStatus===200,'signed POST without staff session');
    $afterEvents=(int)$pdo->query('SELECT COUNT(*) FROM ticket_mail_provider_events')->fetchColumn();
    mail_t11_assert($afterEvents===$beforeEvents+1,'POST created one synthetic event');
    [$postStatus,$body]=$request('POST',$origin.'/api/ticketing/webhook-resend.php',
        $headLines,$httpRaw.' ');
    mail_t11_assert($postStatus===401,'tampered POST rejected');
    mail_t11_assert((int)$pdo->query('SELECT COUNT(*) FROM ticket_mail_provider_events')->fetchColumn()
        ===$afterEvents,'invalid POST did not mutate');
} finally {
    proc_terminate($server);
    proc_close($server);
    putenv('BRVTAL_TICKET_MAIL_TESTING=0');
    putenv('BRVTAL_TICKET_MAIL_WEBHOOK_SECRET');
    foreach ([$fixtureConfig,$routerFile,$serverLog] as $path) if (is_file($path)) unlink($path);
    rmdir($httpDir);
}

// #1874: exercise the encrypted-secret CLI worker in the existing MariaDB T11 gate.
// Keep local fixture state isolated from the webhook and subsequent buyer-auth tests.
(static function (): void {
    require __DIR__ . '/ticketing-mail-worker-secrets.php';
})();
echo "BRVTAL ticket-mail-history integration OK.\n";

// #1889 separate synthetic MariaDB delivery snapshots.
require __DIR__ . '/mail-templates-delivery.php';
