<?php
declare(strict_types=1);
require_once __DIR__.'/../../config/admin_auth.php';
require_once __DIR__.'/../../config/ticketing_event_notice_dispatch.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
if (!brvtal_admin_cookie_secure()) json_response(['ok'=>false,'error'=>'HTTPS_REQUIRED'],403);
if (getenv('BRVTAL_INTEGRATION_TESTS')!=='1') json_response(['ok'=>false,'error'=>'NOTICE_SANDBOX_ONLY'],423);
$method=$_SERVER['REQUEST_METHOD']??'GET';
if (($method==='POST'||($method==='GET'&&($_GET['operation']??null)==='editor'))&&(($config['db']['host']??null)!=='127.0.0.1'||!preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D',(string)($config['db']['name']??''))))
    json_response(['ok'=>false,'error'=>'NOTICE_SANDBOX_ONLY'],423);
brvtal_admin_require();
if (!in_array($method,['GET','POST'],true)) {
    json_response(['ok'=>false,'error'=>'METHOD_NOT_ALLOWED'],405,['Allow'=>'GET, POST']);
}
try {
    $db=db();
    if ($method==='POST') {
        brvtal_admin_require_csrf((string)($_SERVER['HTTP_X_CSRF_TOKEN']??''));
        if ($_GET!==[]||!preg_match('~^application/json(?:\s*;\s*charset=utf-8)?$~iD',(string)($_SERVER['CONTENT_TYPE']??'')))
            throw new InvalidArgumentException('INVALID_COMMAND');
        $raw=file_get_contents('php://input',false,null,0,4097);
        if (!is_string($raw)||strlen($raw)>4096) json_response(['ok'=>false,'error'=>'PAYLOAD_TOO_LARGE'],413);
        $command=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
        if (!is_array($command)||preg_match_all('/"(?:action|event_id|revision|audience_hmac)"\s*:/',$raw)!==count($command))
            throw new InvalidArgumentException('INVALID_COMMAND');
        $result=brvtalNoticeMutate($db,(int)($_SESSION['admin_id']??0),(int)($_SESSION['credential_epoch']??0),$command);
        json_response(['ok'=>true,'data'=>$result]);
    }
    if (($_GET['operation']??null)==='editor') {
        if (count($_GET)!==2) {
            throw new InvalidArgumentException('INVALID_FILTER');
        }
        $event=brvtalNoticeEventId(['event_id'=>$_GET['event_id']??null]);
        $editor=brvtalNoticeEditor($db,$event,(int)($_SESSION['admin_id']??0),(int)($_SESSION['credential_epoch']??0));
        json_response(['ok'=>true,'data'=>$editor,'read_only'=>true]);
    }
    if (($_GET['operation']??null)==='progress') {
        if (count($_GET)!==3) {
            throw new InvalidArgumentException('INVALID_FILTER');
        }
        $event=brvtalNoticeEventId(['event_id'=>$_GET['event_id']??null]);
        $revision=brvtalNoticeEventId(['event_id'=>$_GET['revision']??null]);
        $progress=brvtalNoticeProgress($db, $event, $revision, (int)($_SESSION['admin_id']??0));
        json_response(['ok'=>true,'data'=>$progress,'read_only'=>true]);
    }
    $event=brvtalNoticeEventId($_GET);
    $q=$db->prepare('SELECT staff_role FROM admins WHERE id=? AND is_active=1 LIMIT 1');
    $q->execute([(int)($_SESSION['admin_id']??0)]);
    $role=(string)($q->fetchColumn()?:'');
    $preview=brvtalNoticePreview($db,$event,$role);
    json_response(['ok'=>true,'data'=>$preview,'read_only'=>true]);
} catch (InvalidArgumentException|JsonException) {
    json_response(['ok'=>false,'error'=>$method==='GET'?'INVALID_FILTER':'INVALID_COMMAND'],422);
} catch (DomainException $error) {
    $code=match($error->getMessage()) {'NOTICE_SANDBOX_ONLY'=>'NOTICE_SANDBOX_ONLY','NOTICE_CONFLICT'=>'NOTICE_CONFLICT',default=>'FORBIDDEN'};
    json_response(['ok'=>false,'error'=>$code],match($code){'NOTICE_SANDBOX_ONLY'=>423,'NOTICE_CONFLICT'=>409,default=>403});
} catch (Throwable) {
    json_response(['ok'=>false,'error'=>'NOTICE_UNAVAILABLE'],503);
}
