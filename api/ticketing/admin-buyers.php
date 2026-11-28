<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Content-Type: application/json; charset=utf-8');
// Fail closed before loading production authentication or opening a database connection.
if (getenv('BRVTAL_INTEGRATION_TESTS') !== '1') {
    http_response_code(403);
    echo '{"ok":false,"error":"BUYER_DETAIL_DISABLED"}';
    exit;
}
require_once __DIR__ . '/../../config/admin_auth.php';
require_once __DIR__ . '/../../config/ticketing_admin_buyers.php';
if (!brvtalBuyerAdminFixtureName($config['db']['name'] ?? null)) {
    json_response(['ok'=>false,'error'=>'BUYER_DETAIL_DISABLED'], 403);
}
brvtal_admin_require();
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
    json_response(['ok'=>false,'error'=>'METHOD_NOT_ALLOWED'], 405, ['Allow'=>'GET']);
}
try {
    $result = brvtalBuyerAdminRead(db(), $_GET, (int)($_SESSION['admin_id'] ?? 0));
    json_response(['ok'=>true,'data'=>$result,'read_only'=>true,'currency'=>'COP']);
} catch (DomainException) {
    json_response(['ok'=>false,'error'=>'FORBIDDEN'], 403);
} catch (OutOfBoundsException) {
    json_response(['ok'=>false,'error'=>'BUYER_NOT_FOUND'], 404);
} catch (InvalidArgumentException) {
    json_response(['ok'=>false,'error'=>'INVALID_FILTER'], 422);
} catch (LengthException) {
    json_response(['ok'=>false,'error'=>'BUYER_RANGE_TOO_LARGE'], 422);
} catch (Throwable) {
    json_response(['ok'=>false,'error'=>'BUYER_DETAIL_UNAVAILABLE'], 503);
}
