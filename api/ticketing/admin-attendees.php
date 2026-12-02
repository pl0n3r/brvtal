<?php
declare(strict_types=1);
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');
// #1671: fixture-only, closed before authentication or database access by default.
if (getenv('BRVTAL_TICKET_ATTENDEES_FIXTURE')!=='1') {
    http_response_code(403);
    echo '{"ok":false,"error":"ATTENDEES_DISABLED"}';
    exit;
}
require_once __DIR__.'/../../config/admin_auth.php';
require_once __DIR__.'/../../config/ticketing_attendees.php';
if (!brvtalAttendeesFixture($config['db']['name']??null)) {
    json_response(['ok'=>false,'error'=>'ATTENDEES_DISABLED'],403);
}
brvtal_admin_require();
if (($_SERVER['REQUEST_METHOD']??'')!=='GET') {
    json_response(['ok'=>false,'error'=>'METHOD_NOT_ALLOWED'],405,['Allow'=>'GET']);
}
try {
    $page=brvtalAttendeesRead(db(),(int)($_SESSION['admin_id']??0),$_GET,(string)($_SERVER['REMOTE_ADDR']??''));
    json_response(['ok'=>true,'data'=>$page,'read_only'=>true]);
} catch (DomainException $e) {
    $limited=$e->getMessage()==='CHECKIN_RATE_LIMITED';
    json_response(['ok'=>false,'error'=>$limited?'RATE_LIMITED':'FORBIDDEN'],$limited?429:403);
} catch (InvalidArgumentException) {
    json_response(['ok'=>false,'error'=>'INVALID_FILTER'],422);
} catch (Throwable) {
    json_response(['ok'=>false,'error'=>'ATTENDEES_UNAVAILABLE'],503);
}
