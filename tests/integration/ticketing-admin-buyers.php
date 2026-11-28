<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/ticketing_admin_buyers.php';

function buyersAssert(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function buyersReject(callable $call, string $type): void
{
    try { $call(); }
    catch (Throwable $e) {
        if ($e instanceof $type) return;
        throw $e;
    }
    throw new RuntimeException('Expected ' . $type);
}
foreach ([[],['buyer_id'=>'0'],['buyer_id'=>['1']],['buyer_id'=>'01'],['buyer_id'=>'1','cursor'=>'-1'],
    ['buyer_id'=>'1','limit'=>'51'],['buyer_id'=>'1','from'=>'2026-02-30'],
    ['buyer_id'=>'1','from'=>'2026-11-20','to'=>'2026-11-19']] as $bad) {
    buyersReject(fn() => brvtalBuyerAdminFilters($bad), InvalidArgumentException::class);
}
if (getenv('BRVTAL_INTEGRATION_TESTS') !== '1') { echo "buyers filters OK; database fixture skipped.\n"; exit(0); }
$prefix = (string)getenv('BRVTAL_TEST_DB_NAME');
buyersAssert(brvtalBuyerAdminFixtureName($prefix), 'disposable database only');
buyersAssert(!brvtalBuyerAdminFixtureName('production'), 'production namespace denied');
$name = $prefix . '_buyers_' . bin2hex(random_bytes(4));
$host = getenv('BRVTAL_TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('BRVTAL_TEST_DB_PORT') ?: '3306';
$user = getenv('BRVTAL_TEST_DB_USER') ?: 'root';
$pass = getenv('BRVTAL_TEST_DB_PASS') ?: '';
$opts = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false];
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, $opts);
$server->exec('CREATE DATABASE ' . $name);
try {
    $db = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, $opts);
    foreach ([
        'CREATE TABLE admins (id INT PRIMARY KEY,staff_role VARCHAR(20),is_active TINYINT)',
        'CREATE TABLE ticket_buyers (id INT PRIMARY KEY,email VARCHAR(190),status VARCHAR(20),created_at DATETIME,password_hash VARCHAR(100))',
        'CREATE TABLE ticket_orders (id INT PRIMARY KEY,buyer_id INT,event_id INT,total_cop INT,currency CHAR(3),status VARCHAR(20),created_at_utc DATETIME)',
        'CREATE TABLE ticket_order_items (id INT PRIMARY KEY,order_id INT,event_id INT,ticket_type_id INT,quantity INT,unit_price_cop INT,subtotal_cop INT,ticket_name_snapshot VARCHAR(50))',
        'CREATE TABLE ticket_payment_attempts (id INT PRIMARY KEY,order_id INT,provider VARCHAR(20),provider_reference VARCHAR(50),provider_transaction_id VARCHAR(50),status VARCHAR(20),gross_amount_cop INT,fee_amount_cop INT,fee_vat_cop INT,withheld_amount_cop INT,net_amount_cop INT)',
        'CREATE TABLE ticket_payment_webhook_events (attempt_id INT,provider_transaction_id VARCHAR(50))',
        'CREATE TABLE ticket_pos_sales (id INT PRIMARY KEY,order_id INT,event_id INT,ticket_type_id INT,quantity INT,amount_cop INT,method VARCHAR(20),status VARCHAR(20),shift_id INT,operator_admin_id INT,completed_at_utc DATETIME,unit_price_cop INT)',
        'CREATE TABLE ticket_pos_shifts (id INT PRIMARY KEY,event_id INT,operator_admin_id INT)',
        'CREATE TABLE ticket_courtesy_invites (order_id INT)',
        'CREATE TABLE ticket_refunds (id INT PRIMARY KEY,order_id INT,event_id INT,status VARCHAR(20))',
        'CREATE TABLE ticket_refund_adjustments (refund_id INT,order_id INT,event_id INT,amount_cop INT,recorded_at_utc DATETIME)',
        'CREATE TABLE ticket_entries (id INT PRIMARY KEY,order_item_id INT,public_id VARCHAR(50),token_hash VARCHAR(50))',
        'CREATE TABLE ticket_mail_history (id INT PRIMARY KEY,order_id INT,recipient VARCHAR(190),content VARCHAR(100))',
        "INSERT INTO admins VALUES (1,'admin',1),(2,'door',1),(3,'admin',0),(4,'superadmin',1)",
        "INSERT INTO ticket_buyers VALUES (1,'first@example.test','active','2026-11-01','secret-hash'),(2,'other@example.test','guest','2026-11-02','other-hash')",
        "INSERT INTO ticket_orders VALUES (101,1,1,10000,'COP','paid','2026-11-19 05:00:00'),(102,1,2,20000,'COP','paid','2026-11-19 04:59:59'),(103,1,1,7000,'COP','refunded','2026-11-19 06:00:00'),(104,1,1,0,'COP','draft','2026-11-19 06:00:01'),(201,2,1,99000,'COP','pending','2026-11-19 06:00:00')",
        "INSERT INTO ticket_order_items VALUES (1,101,1,1,1,10000,10000,'Wompi'),(2,102,2,1,1,20000,20000,'POS'),(3,103,1,1,1,7000,7000,'Refunded'),(4,104,1,1,1,0,0,'Courtesy'),(5,201,1,1,1,99000,99000,'Other')",
        "INSERT INTO ticket_payment_attempts VALUES (1,101,'wompi','private-ref','TX-1','approved',10000,0,0,0,10000),(2,103,'wompi','private-ref2','TX-2','approved',7000,0,0,0,7000)",
        "INSERT INTO ticket_payment_webhook_events VALUES (1,'TX-1'),(1,'TX-1'),(2,'TX-2')",
        "INSERT INTO ticket_pos_sales VALUES (1,102,2,1,1,20000,'cash','paid',1,9,'2026-11-19 04:59:59',20000)",
        'INSERT INTO ticket_pos_shifts VALUES (1,2,9)',
        'INSERT INTO ticket_courtesy_invites VALUES (104)',
        "INSERT INTO ticket_refunds VALUES (1,101,1,'refunded'),(2,103,1,'refunded')",
        "INSERT INTO ticket_refund_adjustments VALUES (1,101,1,4000,'2026-11-19 07:00:00'),(2,103,1,7000,'2026-11-19 08:00:00')",
        "INSERT INTO ticket_entries VALUES (1,1,'private-qr','private-token'),(2,2,'private-qr2','private-token2'),(3,5,'other-qr','other-token')",
        "INSERT INTO ticket_mail_history VALUES (1,101,'first@example.test','private-mail'),(2,201,'other@example.test','other-mail')",
    ] as $sql) $db->exec($sql);
    $snapshot = static function () use ($db): string {
        $data = [];
        foreach (['admins','ticket_buyers','ticket_orders','ticket_order_items','ticket_payment_attempts',
            'ticket_payment_webhook_events','ticket_pos_sales','ticket_pos_shifts','ticket_courtesy_invites',
            'ticket_refunds','ticket_refund_adjustments','ticket_entries','ticket_mail_history'] as $table) {
            $data[$table] = $db->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
        }
        return serialize($data);
    };
    $before = $snapshot();
    $input = ['buyer_id'=>'1','event_id'=>'1','from'=>'2026-11-19','to'=>'2026-11-19','limit'=>'1'];
    $a = brvtalBuyerAdminRead($db, $input, 1);
    buyersAssert($a['buyer'] === ['id'=>1,'email'=>'first@example.test','status'=>'active',
        'created_at'=>'2026-11-01 00:00:00'], 'minimal identity without invented name');
    buyersAssert($a['lifetime']['orders'] === 4 && $a['lifetime']['verified_collected_cop'] === 37000
        && $a['lifetime']['refund_cop'] === 11000 && $a['lifetime']['net_after_refunds_cop'] === 26000,
        'lifetime POS, Wompi, partial/full refunds and courtesy');
    buyersAssert($a['cohort']['orders'] === 3 && $a['cohort']['verified_collected_cop'] === 17000
        && $a['cohort']['refund_cop'] === 11000 && $a['cohort']['net_after_refunds_cop'] === 6000,
        'Bogota and event cohort independent of lifetime and cursor');
    $dateOnly = brvtalBuyerAdminRead($db, ['buyer_id'=>'1','from'=>'2026-11-19','to'=>'2026-11-19'], 1);
    buyersAssert($dateOnly['cohort']['orders'] === 3, 'Bogota midnight excludes earlier POS order');
    buyersAssert($a['orders']['rows'][0]['id'] === 104 && $a['orders']['next_cursor'] === 104, 'first page');
    $b = brvtalBuyerAdminRead($db, $input + ['cursor'=>'104'], 1);
    $c = brvtalBuyerAdminRead($db, $input + ['cursor'=>'103'], 1);
    buyersAssert($b['orders']['rows'][0]['id'] === 103 && $b['orders']['next_cursor'] === 103
        && $b['lifetime'] === $a['lifetime'] && $b['cohort'] === $a['cohort'], 'stable keyset and totals');
    buyersAssert($c['orders']['rows'][0]['id'] === 101 && $c['orders']['next_cursor'] === null,
        'last page excludes other buyers');
    $refs = $c['orders']['rows'][0]['relations'];
    buyersAssert($refs['entries']['ids'] === [1] && $refs['refunds']['ids'] === [1]
        && $refs['mail']['ids'] === [1], 'authorized related references only');
    $guest = brvtalBuyerAdminRead($db, ['buyer_id'=>'2'], 4);
    buyersAssert($guest['buyer']['status'] === 'guest' && $guest['lifetime']['orders'] === 1, 'guest identity');
    $encoded = json_encode([$a,$b,$c], JSON_THROW_ON_ERROR);
    foreach (['other@example.test','secret-hash','private-ref','TX-1','private-qr','private-token','private-mail',
        'password_hash','token_hash','recipient','transaction_id','provider_reference'] as $secret) {
        buyersAssert(!str_contains($encoded, $secret), 'private fields not exposed');
    }
    foreach ([0,2,3,99] as $admin) buyersReject(fn() => brvtalBuyerAdminRead($db, $input, $admin), DomainException::class);
    buyersReject(fn() => brvtalBuyerAdminRead($db, ['buyer_id'=>'999'], 1), OutOfBoundsException::class);
    putenv('BRVTAL_INTEGRATION_TESTS=0');
    buyersReject(fn() => brvtalBuyerAdminRead($db, $input, 1), DomainException::class);
    putenv('BRVTAL_INTEGRATION_TESTS=1');
    buyersAssert($snapshot() === $before && !$db->inTransaction(), 'GET and denied reads make no DB writes');
    echo "buyers MariaDB OK\n";
} finally {
    $db = null;
    $server->exec('DROP DATABASE ' . $name);
}
