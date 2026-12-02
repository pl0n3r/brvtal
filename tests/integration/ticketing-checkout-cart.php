<?php
declare(strict_types=1);

// @brvtal-ci database
/** #1929: one order with several ticket types, one hold per type, server prices only. */
require_once __DIR__ . '/../../config/public_ticket_checkout.php';

function cartAssert(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException('CART: ' . $what);
}
function cartRejects(callable $callback, string $what, ?string $code = null): void
{
    try {
        $callback();
    } catch (InvalidArgumentException | DomainException $error) {
        cartAssert($code === null || $error->getMessage() === $code,
            $what . ' (got ' . $error->getMessage() . ')');
        return;
    }
    cartAssert(false, $what . ' was accepted');
}

// Input validation never needs a database.
foreach ([
    [], [['ticket_type_id'=>1]], [['ticket_type_id'=>1,'quantity'=>0]],
    [['ticket_type_id'=>1,'quantity'=>21]], [['ticket_type_id'=>'1','quantity'=>1]],
    [['ticket_type_id'=>1,'quantity'=>1],['ticket_type_id'=>1,'quantity'=>2]],
    [['ticket_type_id'=>1,'quantity'=>15],['ticket_type_id'=>2,'quantity'=>6]],
    [['ticket_type_id'=>1,'quantity'=>1,'price'=>1]],
    array_map(static fn(int $i): array => ['ticket_type_id'=>$i,'quantity'=>1], range(1, 11)),
    ['a'=>['ticket_type_id'=>1,'quantity'=>1]],
] as $bad) {
    cartRejects(fn() => brvtal_public_ticket_checkout_cart_lines($bad), 'invalid lines ' . json_encode($bad));
}
cartAssert(brvtal_public_ticket_checkout_cart_lines([
    ['ticket_type_id'=>31,'quantity'=>2], ['ticket_type_id'=>30,'quantity'=>3],
]) === [30=>3, 31=>2], 'lines are canonicalised by type id');


// #2203: explicit aliases only; no cross-origin or cross-event URL attribution.
$refServer = ['HTTP_HOST'=>'www.example.test','REQUEST_URI'=>'/events/demo',
    'HTTP_REFERER'=>'https://www.example.test/events/demo?ref=refcode-a&unrelated=ignored'];
cartAssert(brvtal_public_ticket_checkout_referral([], [], array_replace($refServer,
    ['HTTP_REFERER'=>'https://www.example.test/events/demo?other=ignored']))===null,'unrelated query ignored');
cartAssert(brvtal_public_ticket_checkout_referral([], [], $refServer)==='REFCODE-A','same-origin link alias');
cartAssert(brvtal_public_ticket_checkout_referral(['ref'=>'refcode-b'], ['ref'=>'REFCODE-A'], $refServer)==='REFCODE-B','explicit input precedence');
cartAssert(brvtal_public_ticket_checkout_referral([], ['ref'=>'REFCODE-C'], $refServer)==='REFCODE-C','query alias');
cartAssert(brvtal_public_ticket_checkout_referral(['ref'=>['REFCODE-A']], [], $refServer)===null,'array ignored');
cartAssert(brvtal_public_ticket_checkout_referral([], ['ref'=>str_repeat('A',65)], $refServer)===null,'oversized query ignored');
foreach (['https://evil.example.test/events/demo?ref=REFCODE-A',
    'https://www.example.test/events/other?ref=REFCODE-A',
    'http://www.example.test/events/demo?ref=REFCODE-A',
    'https://user@www.example.test/events/demo?ref=REFCODE-A'] as $badRef) {
    cartAssert(brvtal_public_ticket_checkout_referral([], [], array_replace($refServer,
        ['HTTP_REFERER'=>$badRef]))===null,'foreign referral ignored');
}
cartAssert(brvtal_public_ticket_checkout_referral([], [], [])===null,'absent referral ignored');

if (getenv('BRVTAL_INTEGRATION_TESTS') !== '1') {
    echo "BRVTAL cart line validation passed; MariaDB checks run in disposable CI database.\n";
    exit(0);
}
$base = (string)getenv('BRVTAL_TEST_DB_NAME');
cartAssert((bool)preg_match('/^brvtal_test[A-Za-z0-9_]*$/D', $base), 'disposable DB namespace');
$host = (string)(getenv('BRVTAL_TEST_DB_HOST') ?: '127.0.0.1');
$port = (int)(getenv('BRVTAL_TEST_DB_PORT') ?: 3306);
$user = (string)(getenv('BRVTAL_TEST_DB_USER') ?: 'root');
$pass = (string)(getenv('BRVTAL_TEST_DB_PASS') ?: '');
$opt = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false];
$server = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, $opt);
$name = $base . '_cart_' . bin2hex(random_bytes(3));
$server->exec("CREATE DATABASE $name");
register_shutdown_function(static function () use ($server, $name): void {
    try { $server->exec("DROP DATABASE IF EXISTS $name"); } catch (Throwable) {}
});
$db = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, $opt);
foreach ([
    "CREATE TABLE events (id INT UNSIGNED PRIMARY KEY,status VARCHAR(32),event_date DATETIME,published_at DATETIME,max_per_buyer INT UNSIGNED NULL DEFAULT NULL)",
    "CREATE TABLE event_ticket_types (id INT UNSIGNED PRIMARY KEY,event_id INT UNSIGNED,
        name VARCHAR(120) NOT NULL,price INT UNSIGNED NOT NULL,sort_order INT NOT NULL DEFAULT 0,
        status VARCHAR(32),currency VARCHAR(3),available_from DATETIME,available_until DATETIME,
        min_per_order INT UNSIGNED NULL DEFAULT NULL,max_per_order INT UNSIGNED NULL DEFAULT NULL)",
    "CREATE TABLE ticket_inventory_events (event_id INT UNSIGNED PRIMARY KEY,capacity INT UNSIGNED)",
    "CREATE TABLE ticket_inventory_types (ticket_type_id INT UNSIGNED PRIMARY KEY,
        event_id INT UNSIGNED,capacity INT UNSIGNED,courtesy_capacity INT UNSIGNED DEFAULT 0)",
    "CREATE TABLE ticket_buyers (id BIGINT UNSIGNED PRIMARY KEY,status VARCHAR(20),email_verified_at DATETIME(6),email VARCHAR(190))",
    "CREATE TABLE ticket_orders (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,event_id INT UNSIGNED,
        buyer_id BIGINT UNSIGNED,status VARCHAR(20),public_id BINARY(16),checkout_key_hash CHAR(64) UNIQUE,
        currency CHAR(3),total_cop BIGINT UNSIGNED,expires_at_utc DATETIME(6),updated_at_utc DATETIME(6))",
    "CREATE TABLE ticket_order_items (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,order_id BIGINT UNSIGNED,ticket_type_id INT UNSIGNED,
        quantity INT,event_id INT UNSIGNED,ticket_name_snapshot VARCHAR(120),
        unit_price_cop BIGINT UNSIGNED,subtotal_cop BIGINT UNSIGNED,currency CHAR(3))",
    "CREATE TABLE ticket_inventory_holds (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,order_id BIGINT UNSIGNED,
        event_id INT UNSIGNED,ticket_type_id INT UNSIGNED,quantity INT,kind VARCHAR(20),status VARCHAR(20),
        expires_at_utc DATETIME(6),UNIQUE KEY uq_hold_order_type(order_id,ticket_type_id))",
    "CREATE TABLE ticket_payment_attempts (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        order_id BIGINT UNSIGNED,provider VARCHAR(24),provider_reference VARCHAR(190),
        idempotency_key_hash CHAR(64),gross_amount_cop BIGINT UNSIGNED,status VARCHAR(20))",
] as $ddl) $db->exec($ddl);

foreach ([
    'BRVTAL_TICKET_WOMPI_MODE=mock', 'BRVTAL_TICKET_WOMPI_TESTING=1',
    'BRVTAL_TICKET_WOMPI_PUBLIC_KEY=pub_test_cart_fixture', 'BRVTAL_TICKET_WOMPI_PRIVATE_KEY=prv_test_cart_fixture',
    'BRVTAL_TICKET_WOMPI_INTEGRITY_SECRET=test_integrity_cart_fixture',
    'BRVTAL_TICKET_WOMPI_ENABLED_METHODS=CARD,NEQUI', 'BRVTAL_TICKET_WOMPI_RETURN_URL=https://example.test/return',
] as $setting) putenv($setting);

$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$eventAt = $now->modify('+5 days')->setTimezone(new DateTimeZone('America/Bogota'))->format('Y-m-d H:i:s');
$from = $now->modify('-1 day')->format('Y-m-d H:i:s');
$until = $now->modify('+2 days')->format('Y-m-d H:i:s');
$db->prepare("INSERT INTO events(id,status,event_date,published_at) VALUES (1,'published',?,?),(2,'published',?,?)")
    ->execute([$eventAt, $from, $eventAt, $from]);
$types = $db->prepare("INSERT INTO event_ticket_types
    (id,event_id,name,price,status,currency,available_from,available_until) VALUES (?,?,?,?, 'active','COP',?,?)");
foreach ([[10,1,'Preventa',25000],[11,1,'VIP',60000],[12,1,'Mesa',150000],[20,2,'Otro evento',10000]] as $row) {
    $types->execute([...$row, $from, $until]);
}
$db->exec('INSERT INTO ticket_inventory_events VALUES (1,10),(2,10)');
$db->exec('INSERT INTO ticket_inventory_types VALUES (10,1,6,0),(11,1,3,0),(12,1,1,0),(20,2,5,0)');

$cart = ['lines'=>[['ticket_type_id'=>11,'quantity'=>1],['ticket_type_id'=>10,'quantity'=>2]],
    'idempotency_key'=>str_repeat('c', 24), 'method'=>'CARD'];
$first = brvtal_public_ticket_checkout_prepare($db, 1, 7, $cart);
$orderId = (int)$first['order_id'];
cartAssert($orderId > 0, 'order created');
$items = $db->query("SELECT ticket_type_id,quantity,unit_price_cop,subtotal_cop,ticket_name_snapshot
    FROM ticket_order_items WHERE order_id=$orderId ORDER BY ticket_type_id")->fetchAll();
cartAssert(count($items) === 2, 'one item per ticket type');
cartAssert((int)$items[0]['ticket_type_id'] === 10 && (int)$items[0]['quantity'] === 2
    && (int)$items[0]['subtotal_cop'] === 50000 && $items[0]['ticket_name_snapshot'] === 'Preventa', 'Preventa line');
cartAssert((int)$items[1]['ticket_type_id'] === 11 && (int)$items[1]['subtotal_cop'] === 60000, 'VIP line');
cartAssert((int)$db->query("SELECT total_cop FROM ticket_orders WHERE id=$orderId")->fetchColumn() === 110000,
    'order total is the sum of server prices');
$holds = $db->query("SELECT ticket_type_id,quantity FROM ticket_inventory_holds
    WHERE order_id=$orderId AND status='active' ORDER BY ticket_type_id")->fetchAll();
cartAssert(array_map(fn($h) => [(int)$h['ticket_type_id'], (int)$h['quantity']], $holds) === [[10,2],[11,1]],
    'one active hold per ticket type');
cartAssert($first['checkout']['amount_in_cents'] === 11000000, 'provider amount equals the order total');

// Idempotent retry: same lines in any order => same order and reference.
$retry = $cart;
$retry['lines'] = array_reverse($cart['lines']);
$again = brvtal_public_ticket_checkout_prepare($db, 1, 7, $retry);
cartAssert($again === $first, 'retry returns the same order and payment reference');
cartAssert((int)$db->query('SELECT COUNT(*) FROM ticket_orders')->fetchColumn() === 1, 'no duplicate order');
$changed = $cart;
$changed['lines'][1]['quantity'] = 3;
cartRejects(fn() => brvtal_public_ticket_checkout_prepare($db, 1, 7, $changed),
    'retry with different lines', 'CHECKOUT_RETRY_CONFLICT');

// Insufficient capacity, foreign types and unknown methods leave no order or hold behind.
$before = (int)$db->query('SELECT COUNT(*) FROM ticket_orders')->fetchColumn();
$holdsBefore = (int)$db->query('SELECT COUNT(*) FROM ticket_inventory_holds')->fetchColumn();
foreach ([
    [[['ticket_type_id'=>10,'quantity'=>1],['ticket_type_id'=>12,'quantity'=>2]], 'too many Mesa'],
    [[['ticket_type_id'=>10,'quantity'=>1],['ticket_type_id'=>20,'quantity'=>1]], 'type from another event'],
    [[['ticket_type_id'=>10,'quantity'=>1],['ticket_type_id'=>99,'quantity'=>1]], 'unknown type'],
] as $i => [$lines, $what]) {
    cartRejects(fn() => brvtal_public_ticket_checkout_prepare($db, 1, 9,
        ['lines'=>$lines, 'idempotency_key'=>str_repeat((string)$i, 20), 'method'=>'CARD']), $what);
}
cartRejects(fn() => brvtal_public_ticket_checkout_prepare($db, 1, 9,
    ['lines'=>[['ticket_type_id'=>10,'quantity'=>1]], 'idempotency_key'=>str_repeat('p', 20), 'method'=>'PSE']),
    'method outside the enabled list');
cartRejects(fn() => brvtal_public_ticket_checkout_prepare($db, 1, 9,
    ['lines'=>[['ticket_type_id'=>10,'quantity'=>1]], 'idempotency_key'=>str_repeat('q', 20), 'method'=>'CARD',
     'promo_code'=>'PROMO2026']), 'promo codes stay single-type');
cartAssert((int)$db->query('SELECT COUNT(*) FROM ticket_orders')->fetchColumn() === $before, 'failed carts roll back orders');
cartAssert((int)$db->query('SELECT COUNT(*) FROM ticket_inventory_holds')->fetchColumn() === $holdsBefore,
    'failed carts roll back holds');

// Capacity already held by the first cart is respected: 3 VIP minus 1 held leaves 2.
cartRejects(fn() => brvtal_public_ticket_checkout_prepare($db, 1, 10,
    ['lines'=>[['ticket_type_id'=>11,'quantity'=>3]], 'idempotency_key'=>str_repeat('v', 20), 'method'=>'NEQUI']),
    'held VIP seats are not oversold');
$ok = brvtal_public_ticket_checkout_prepare($db, 1, 10,
    ['lines'=>[['ticket_type_id'=>11,'quantity'=>2],['ticket_type_id'=>12,'quantity'=>1]],
     'idempotency_key'=>str_repeat('w', 20), 'method'=>'NEQUI']);
cartAssert((int)$ok['order_id'] > $orderId, 'remaining capacity can still be sold');

// The single-type form keeps working unchanged.
$single = brvtal_public_ticket_checkout_prepare($db, 1, 11,
    ['ticket_type_id'=>10,'quantity'=>1,'idempotency_key'=>str_repeat('s', 20),'method'=>'CARD']);
cartAssert((int)$single['order_id'] > 0, 'single-type checkout still works');
// #1940: contention on the event row fails fast and retryable instead of hanging.
$blocker = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, $opt);
$blocker->beginTransaction();
$blocker->query('SELECT id FROM events WHERE id=1 FOR UPDATE')->fetchAll();
$started = microtime(true);
cartRejects(fn() => brvtal_public_ticket_checkout_prepare($db, 1, 12,
    ['lines'=>[['ticket_type_id'=>10,'quantity'=>1]], 'idempotency_key'=>str_repeat('z', 20), 'method'=>'CARD']),
    'locked event row', 'CHECKOUT_RETRYABLE');
$waited = microtime(true) - $started;
$blocker->rollBack();
cartAssert($waited < 15, sprintf('lock wait is capped (waited %.1fs)', $waited));
$after = brvtal_public_ticket_checkout_prepare($db, 1, 12,
    ['lines'=>[['ticket_type_id'=>10,'quantity'=>1]], 'idempotency_key'=>str_repeat('z', 20), 'method'=>'CARD']);
cartAssert((int)$after['order_id'] > 0, 'the same intent succeeds once the lock is released');


// #2120: a read never acquires new inventory, creates an attempt or re-quotes.
$db->exec("INSERT INTO ticket_buyers(id,status,email_verified_at) VALUES (7,'active',UTC_TIMESTAMP(6)),(10,'guest',NULL),
    (11,'active',UTC_TIMESTAMP(6)),(12,'active',UTC_TIMESTAMP(6))");
$token = brvtal_public_ticket_checkout_order_token($db, $orderId);
$mesaId = (int)$ok['order_id'];
$mesaToken = brvtal_public_ticket_checkout_order_token($db, $mesaId);
$mesaIntent = ['lines'=>[['ticket_type_id'=>11,'quantity'=>2],['ticket_type_id'=>12,'quantity'=>1]],
    'idempotency_key'=>str_repeat('w',20), 'method'=>'NEQUI'];
$db->exec("UPDATE event_ticket_types SET price=price+10000 WHERE event_id=1");
$offers = brvtal_public_ticket_checkout_offers($db,1);
cartAssert(!in_array(12, array_column($offers['offers'] ?? [], 'id'), true), 'last Mesa held: no public capacity');
cartAssert(array_key_exists('max_per_buyer', $offers) && $offers['max_per_buyer'] === null,
    'unconfigured event limit stays null');
foreach ($offers['offers'] as $offer) {
    cartAssert(array_key_exists('min_per_order', $offer) && $offer['min_per_order'] === null
        && array_key_exists('max_per_order', $offer) && $offer['max_per_order'] === null,
        'unconfigured type limits stay null');
}
$readRows = (static fn(): array => array_map(static fn($table) => $db->query("SELECT * FROM $table ORDER BY id")->fetchAll(),
    ['ticket_orders','ticket_inventory_holds','ticket_payment_attempts']));
$beforeRead = $readRows();
$denied = ['state'=>'unverified','replayed'=>false,'can_start_payment'=>false];
$_SESSION = ['buyer_id'=>7];
$recovered = brvtal_public_ticket_checkout_snapshot($db,1,$retry);
cartAssert($recovered['state']==='reserved' && $recovered['replayed'] && !$recovered['can_start_payment']
    && $recovered['snapshot']['order_token']===$token
    && $recovered['snapshot']['total_cop']===110000 && $recovered['snapshot']['method']==='CARD'
    && array_column($recovered['snapshot']['lines'],'unit_price_cop')===[25000,60000]
    && array_column($recovered['snapshot']['lines'],'quantity')===[2,1]
    && $recovered['snapshot']['expires_at_utc']!==null, 'verified lost response returns frozen exact intent');
$byToken = brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$token]);
cartAssert(!$byToken['replayed'] && $byToken['snapshot']===$recovered['snapshot'], 'token plus verified identity');
cartAssert($byToken['can_start_payment']===false && $byToken['snapshot']['payment_state']==='created', 'snapshot alone never authorizes starting payment');
cartAssert(!isset($byToken['checkout']) && !isset($byToken['snapshot']['reference']), 'no widget or provider credentials');
foreach ([$changed, array_replace($retry,['method'=>'NEQUI']),
    array_replace($retry,['idempotency_key'=>str_repeat('x',24)])] as $wrong) {
    cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,$wrong)===$denied, 'different intent rejected');
}
cartAssert(brvtal_public_ticket_checkout_snapshot($db,2,['order_token'=>$token])===$denied, 'other event rejected');
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$mesaToken])===$denied, 'other buyer rejected');
$_SESSION = ['buyer_id'=>11];
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,$retry)===$denied, 'same intent key cannot cross buyers');
$_SESSION = [];
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$mesaToken])===$denied, 'bearer alone rejected');
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,$mesaIntent)===$denied, 'no anonymous lost-response escalation');
$grant = ['buyer_id'=>10,'created_new'=>false,'issued_at'=>time()];
$_SESSION = ['buyer_checkout_orders'=>[$mesaId=>$grant]];
$mesa = brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$mesaToken]);
cartAssert($mesa['state']==='reserved' && $mesa['snapshot']['method']==='NEQUI'
    && $mesa['snapshot']['total_cop']===270000 && !$mesa['can_start_payment'], 'own grant restores last reserved unit');
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$token])===$denied, 'other grant rejected');
$_SESSION['buyer_checkout_orders'][$mesaId]['issued_at'] = time()-7201;
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$mesaToken])===$denied, 'expired grant rejected');
$_SESSION['buyer_checkout_orders'][$mesaId] = array_replace($grant,['buyer_id'=>7]);
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$mesaToken])===$denied, 'grant buyer mismatch');
$_SESSION = ['buyer_id'=>10,'buyer_checkout_new_order'=>$mesaId];
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$mesaToken])===$denied, 'unpaid account grant rejected');
cartAssert($readRows()===$beforeRead, 'all recovery and denial paths are strictly read-only');

$_SESSION = ['buyer_id'=>7];
$db->exec("UPDATE ticket_payment_attempts SET status='pending' WHERE order_id=$orderId");
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,$retry)['state']==='payment_pending', 'persisted pending payment cannot restart');
$db->exec("UPDATE ticket_payment_attempts SET status='error' WHERE order_id=$orderId");
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,$retry)['state']==='unverified', 'uncertain payment cannot restart');
$db->exec("UPDATE ticket_payment_attempts SET status='approved' WHERE order_id=$orderId");
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,$retry)['state']==='unverified', 'approval without paid order is uncertain');
$db->exec("UPDATE ticket_orders SET status='paid' WHERE id=$orderId");
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,$retry)['state']==='approved', 'terminal paid outcome read only');
$db->exec("UPDATE ticket_orders SET status='pending' WHERE id=$orderId");
$db->exec("UPDATE ticket_payment_attempts SET status='created' WHERE order_id=$orderId");
$db->exec("UPDATE ticket_inventory_holds SET expires_at_utc=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE order_id=$orderId");
$expiredRows = $readRows();
$expired = brvtal_public_ticket_checkout_snapshot($db,1,$retry);
cartAssert($expired['state']==='expired' && !$expired['can_start_payment'] && $readRows()===$expiredRows,
    'expired hold not reactivated or mutated');
$db->exec("UPDATE ticket_payment_attempts SET gross_amount_cop=1 WHERE order_id=$orderId");
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,$retry)===$denied, 'attempt amount mismatch');
$db->exec("UPDATE ticket_orders SET status='paid' WHERE id=$mesaId");
$db->exec("UPDATE ticket_payment_attempts SET status='approved' WHERE order_id=$mesaId");
$_SESSION = ['buyer_id'=>10,'buyer_checkout_new_order'=>$mesaId];
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$mesaToken])['state']==='approved',
    'paid checkout session reads its own grant');
cartAssert(brvtal_public_ticket_checkout_snapshot($db,1,['order_token'=>$token])===$denied, 'paid session remains scoped');
$_SESSION = [];

// #2180: nullable rules preserve all the legacy scenarios above. Exercise
// configured limits on a separate event with ample stock and synthetic emails.
$db->prepare("INSERT INTO events(id,status,event_date,published_at,max_per_buyer)
    VALUES (3,'published',?,?,3)")->execute([$eventAt,$from]);
foreach ([[30,3,'General',25000],[31,3,'VIP',60000]] as $row) {
    $types->execute([...$row,$from,$until]);
}
$db->exec("INSERT INTO ticket_inventory_events VALUES (3,20)");
$db->exec("INSERT INTO ticket_inventory_types VALUES (30,3,10,0),(31,3,10,0)");
$db->exec("UPDATE event_ticket_types SET min_per_order=2,max_per_order=3 WHERE id=30");
$publicLimits = brvtal_public_ticket_checkout_offers($db,3);
$byType = array_column($publicLimits['offers'] ?? [], null, 'id');
cartAssert($publicLimits['max_per_buyer'] === 3 && $byType[30]['min_per_order'] === 2
    && $byType[30]['max_per_order'] === 3 && $byType[31]['min_per_order'] === null
    && $byType[31]['max_per_order'] === null, 'public configuration only, per event and type');
cartAssert($byType[30]['available'] === 10, 'stock projection remains independent of buyer limits');
$db->exec("INSERT INTO ticket_buyers(id,status,email) VALUES
    (21,'guest',' Limit@Example.test '),(22,'guest','limit@example.test'),
    (23,'guest','other@example.test')");
$buy = (static fn(PDO $conn, int $buyer, int $type, int $qty, string $key): array => brvtal_public_ticket_checkout_prepare($conn,3,$buyer,
    ['ticket_type_id'=>$type,'quantity'=>$qty,'idempotency_key'=>str_repeat($key,24),'method'=>'CARD']));
$rejectLimit = static function (callable $call,string $reason): void {
    try {
        $call();
    } catch (BrvtalCheckoutPurchaseLimit $error) {
        cartAssert($error->getMessage()==='PURCHASE_LIMIT' && $error->reason===$reason,
            'neutral limit code and exact reason');
        return;
    }
    throw new RuntimeException('CART: purchase limit was not enforced');
};
$rejectLimit(fn()=>$buy($db,21,30,1,'a'),'below_min');
$rejectLimit(fn()=>$buy($db,21,30,4,'b'),'above_type_max');
$limited = $buy($db,21,30,2,'c');
$limitedId = (int)$limited['order_id'];
$second = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",$user,$pass,$opt);
$rejectLimit(fn()=>$buy($second,22,30,2,'d'),'above_buyer_max');
$limitCart = ['lines'=>[['ticket_type_id'=>30,'quantity'=>2],['ticket_type_id'=>31,'quantity'=>1]],
    'idempotency_key'=>str_repeat('e',24),'method'=>'CARD'];
$rejectLimit(fn()=>brvtal_public_ticket_checkout_prepare($second,3,22,$limitCart),'above_buyer_max');
$db->exec("UPDATE events SET max_per_buyer=1 WHERE id=3");
cartAssert($buy($db,21,30,2,'c')===$limited,'idempotent retry does not re-evaluate changed limits');
$db->exec("UPDATE events SET max_per_buyer=3 WHERE id=3");
$db->exec("UPDATE ticket_orders SET status='paid' WHERE id=$limitedId");
// Paid plus still-active hold represents two units, not four.
$last = $buy($second,22,31,1,'f');
$lastId = (int)$last['order_id'];
$rejectLimit(fn()=>$buy($db,21,31,1,'g'),'above_buyer_max');
// Finalized partial refunds credit only the units actually refunded.
$db->exec("CREATE TABLE ticket_entries (id BIGINT UNSIGNED PRIMARY KEY,order_item_id BIGINT UNSIGNED,status VARCHAR(20))");
$db->exec("CREATE TABLE ticket_refunds (id BIGINT UNSIGNED PRIMARY KEY,order_id BIGINT UNSIGNED,event_id INT UNSIGNED,status VARCHAR(20))");
$db->exec("CREATE TABLE ticket_refund_entries (refund_id BIGINT UNSIGNED,entry_id BIGINT UNSIGNED,PRIMARY KEY(refund_id,entry_id))");
$lineId = (int)$db->query("SELECT id FROM ticket_order_items WHERE order_id=$limitedId")->fetchColumn();
$db->exec("INSERT INTO ticket_entries VALUES (1,$lineId,'refunded')");
$db->exec("INSERT INTO ticket_refunds VALUES (1,$limitedId,3,'requested')");
$db->exec("INSERT INTO ticket_refund_entries VALUES (1,1)");
$rejectLimit(fn()=>$buy($db,21,31,1,'g'),'above_buyer_max');
$db->exec("UPDATE ticket_refunds SET status='refunded' WHERE id=1");
$partial = $buy($db,21,31,1,'k');
$partialId = (int)$partial['order_id'];
$db->exec("UPDATE ticket_orders SET status='cancelled' WHERE id=$partialId");
$db->exec("UPDATE ticket_inventory_holds SET status='released' WHERE order_id=$partialId");

$db->exec("UPDATE ticket_inventory_holds SET expires_at_utc=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND
    WHERE order_id=$lastId");
$replacement = $buy($db,22,31,1,'h');
$db->exec("UPDATE ticket_orders SET status='refunded' WHERE id=$limitedId");
$db->exec("UPDATE ticket_orders SET status='cancelled' WHERE id=".(int)$replacement['order_id']);
$cartPurchase = brvtal_public_ticket_checkout_prepare($second,3,22,$limitCart);
cartAssert((int)$cartPurchase['order_id']>0,'expired, refunded and cancelled orders release limits');
cartAssert(brvtal_public_ticket_checkout_prepare($db,3,22,$limitCart)===$cartPurchase,
    'multitype replay remains one order');
$rejectLimit(fn()=>$buy($db,21,31,1,'i'),'above_buyer_max');
cartAssert((int)$buy($second,23,31,1,'j')['order_id']>0,'different email has separate limit');

// Two independent processes, separate connections, same normalized email.
$db->prepare("INSERT INTO events(id,status,event_date,published_at,max_per_buyer)
    VALUES (4,'published',?,?,2)")->execute([$eventAt,$from]);
$types->execute([40,4,'Concurrent',25000,$from,$until]);
$db->exec("INSERT INTO ticket_inventory_events VALUES (4,4)");
$db->exec("INSERT INTO ticket_inventory_types VALUES (40,4,4,0)");
$db->exec("INSERT INTO ticket_buyers(id,status,email) VALUES (24,'guest','Race@Example.test'),(25,'guest','race@example.test')");
$worker = <<<'PHP'
require $argv[1];
$host = (string)(getenv('BRVTAL_TEST_DB_HOST') ?: '127.0.0.1');
$port = (int)(getenv('BRVTAL_TEST_DB_PORT') ?: 3306);
$conn = new PDO("mysql:host=$host;port=$port;dbname={$argv[2]};charset=utf8mb4",
    (string)(getenv('BRVTAL_TEST_DB_USER') ?: 'root'), (string)(getenv('BRVTAL_TEST_DB_PASS') ?: ''),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
echo "ready\n";
fflush(STDOUT);
try {
    brvtal_public_ticket_checkout_prepare($conn,4,(int)$argv[3],[
        'ticket_type_id'=>40,'quantity'=>2,'idempotency_key'=>str_repeat($argv[4],24),'method'=>'CARD']);
    echo "ok\n";
} catch (BrvtalCheckoutPurchaseLimit $error) {
    echo $error->reason . "\n";
}
PHP;
$workers = [];
$db->beginTransaction();
try {
    $db->query('SELECT id FROM events WHERE id=4 FOR UPDATE')->fetchAll();
    foreach ([[24,'l'],[25,'m']] as [$buyer,$key]) {
        $proc = proc_open([PHP_BINARY,'-r',$worker,__DIR__.'/../../config/public_ticket_checkout.php',$name,(string)$buyer,$key],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($proc)) throw new RuntimeException('CART: concurrent worker failed to start');
        fclose($pipes[0]);
        $workers[] = [$proc,$pipes[1],$pipes[2]];
    }
    foreach ($workers as [, $stdout]) {
        stream_set_timeout($stdout,10);
        cartAssert(trim((string)fgets($stdout))==='ready','worker reached checkout barrier');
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
    cartAssert(proc_close($proc)===0 && $error==='','worker exited without errors');
}
sort($outcomes);
cartAssert($outcomes===['above_buyer_max','ok'],'only one concurrent checkout wins the buyer limit');
cartAssert((int)$db->query('SELECT COUNT(*) FROM ticket_orders WHERE event_id=4')->fetchColumn()===1,
    'rejected concurrent checkout leaves no order');
cartAssert((int)$db->query("SELECT SUM(quantity) FROM ticket_inventory_holds WHERE event_id=4 AND status='active'")->fetchColumn()===2,
    'concurrent checkout leaves only the winning hold');


// #2203: the actual T26 migration and service, on a disposable checkout DB.
// Hold association is via order_id, not a second referral field or mutable alias.
$db->exec((string)file_get_contents(__DIR__.'/../../database/migration_ticketing_promoters_01.sql'));
$promoterA = brvtalPromoterCreate($db,'PROMOTER-A');
$promoterB = brvtalPromoterCreate($db,'PROMOTER-B');
$refA = brvtalPromoterCreateCode($db,$promoterA,'REFCODE-A');
$refB = brvtalPromoterCreateCode($db,$promoterB,'REFCODE-B');
$pausedRef = brvtalPromoterCreateCode($db,$promoterB,'REFCODE-X');
brvtalPromoterDeactivateCode($db,$promoterB,$pausedRef);
$disabledPromoter = brvtalPromoterCreate($db,'PROMOTER-X');
brvtalPromoterCreateCode($db,$disabledPromoter,'REFCODE-Y');
brvtalPromoterDeactivate($db,$disabledPromoter);
$db->prepare("INSERT INTO events(id,status,event_date,published_at)
    VALUES (5,'published',?,?)")->execute([$eventAt,$from]);
foreach ([[50,5,'General',25000],[51,5,'VIP',60000]] as $row) $types->execute([...$row,$from,$until]);
$db->exec('INSERT INTO ticket_inventory_events VALUES (5,30)');
$db->exec('INSERT INTO ticket_inventory_types VALUES (50,5,15,0),(51,5,15,0)');
$refCart = ['lines'=>[['ticket_type_id'=>50,'quantity'=>1],['ticket_type_id'=>51,'quantity'=>1]],
    'method'=>'CARD','idempotency_key'=>str_repeat('refcart-',3),'ref'=>' refcode-a '];
$attributed = brvtal_public_ticket_checkout_prepare($db,5,7,$refCart);
$attributedId = (int)$attributed['order_id'];
$attribution = static function (int $id) use ($db): ?int {
    $q=$db->prepare('SELECT promoter_code_id FROM ticket_orders WHERE id=?');
    $q->execute([$id]);
    $value=$q->fetchColumn();
    cartAssert($value!==false,'order exists for attribution');
    return $value===null ? null : (int)$value;
};
cartAssert($attribution($attributedId)===$refA,'valid cart referral stored');
$q=$db->prepare('SELECT COUNT(*) FROM ticket_inventory_holds h JOIN ticket_orders o ON o.id=h.order_id
    WHERE h.order_id=? AND h.status="active" AND o.promoter_code_id=?');
$q->execute([$attributedId,$refA]);
cartAssert((int)$q->fetchColumn()===2,'both holds resolve to attributed order');
cartAssert((int)$db->query("SELECT total_cop FROM ticket_orders WHERE id=$attributedId")->fetchColumn()===85000,
    'referral never changes price');
brvtalPromoterDeactivateCode($db,$promoterA,$refA);
foreach (['REFCODE-B','REFCODE-X',null] as $changed) {
    cartAssert(brvtal_public_ticket_checkout_prepare($db,5,7,array_replace($refCart,['ref'=>$changed]))===$attributed,
        'replay returns same checkout despite changed or disabled reference');
    cartAssert($attribution($attributedId)===$refA,'attribution remains frozen');
}
$singleRef = ['ticket_type_id'=>50,'quantity'=>1,'method'=>'CARD',
    'idempotency_key'=>str_repeat('refsingle-',3),'ref'=>'REFCODE-B'];
$singleResult = brvtal_public_ticket_checkout_prepare($db,5,7,$singleRef);
cartAssert($attribution((int)$singleResult['order_id'])===$refB,'single ticket referral stored');
cartAssert(!array_key_exists('promoter_code_id',$singleResult) && !array_key_exists('ref',$singleResult),'no attribution exposed in checkout payload');
foreach (['REFCODE-X','REFCODE-Y','UNKNOWN-REF','!', ['REFCODE-B'], str_repeat('A',65)] as $i=>$invalidRef) {
    $invalidInput=array_replace($singleRef,['idempotency_key'=>str_repeat('ref-invalid-'.$i.'-',2),'ref'=>$invalidRef]);
    $unattributed=brvtal_public_ticket_checkout_prepare($db,5,7,$invalidInput);
    cartAssert($attribution((int)$unattributed['order_id'])===null,'invalid or inactive referral ignored');
    cartAssert(brvtal_public_ticket_checkout_prepare($db,5,7,array_replace($invalidInput,['ref'=>'REFCODE-B']))===$unattributed
        && $attribution((int)$unattributed['order_id'])===null,'late referral cannot rewrite replay');
}
putenv('BRVTAL_INTEGRATION_TESTS=0');
try {
    $dormant=brvtal_public_ticket_checkout_prepare($db,5,7,array_replace($singleRef,
        ['idempotency_key'=>str_repeat('ref-dormant-',2)]));
    cartAssert($attribution((int)$dormant['order_id'])===null,'non-integration checkout does not collect attribution');
} finally { putenv('BRVTAL_INTEGRATION_TESTS=1'); }
$beforeRefOrders=(int)$db->query('SELECT COUNT(*) FROM ticket_orders WHERE event_id=5')->fetchColumn();
cartRejects(fn()=>brvtal_public_ticket_checkout_prepare($db,5,7,array_replace($singleRef,
    ['quantity'=>15,'idempotency_key'=>str_repeat('ref-fail-',3)])),'failed attributed checkout');
cartAssert((int)$db->query('SELECT COUNT(*) FROM ticket_orders WHERE event_id=5')->fetchColumn()===$beforeRefOrders,
    'failed hold rolls back order and attribution');

// #2207: use the real dormant marketing ledger, not a mocked consent write.
cartAssert(brvtal_public_ticket_checkout_marketing_load(),'optional module loads for synthetic checkout');
$db->exec((string)file_get_contents(__DIR__.'/../../database/migration_marketing_consent_01.sql'));
$db->prepare("INSERT INTO events(id,status,event_date,published_at) VALUES (6,'published',?,?)")
    ->execute([$eventAt,$from]);
$types->execute([60,6,'General',20000,$from,$until]);
$db->exec('INSERT INTO ticket_inventory_events VALUES (6,30)');
$db->exec('INSERT INTO ticket_inventory_types VALUES (60,6,30,0)');
$db->exec("INSERT INTO ticket_buyers(id,status,email_verified_at,email) VALUES
    (70,'active',UTC_TIMESTAMP(6),'verified@example.test'),
    (71,'guest',NULL,'guest@example.test'),(72,'active',NULL,'unverified@example.test'),
    (73,'blocked',UTC_TIMESTAMP(6),'blocked@example.test')");
$version = BRVTAL_MARKETING_CHECKOUT_VERSION;
$yes = ['marketing_opt_in'=>true,'marketing_consent_version'=>$version];
foreach ([[], ['marketing_opt_in'=>true], array_replace($yes,['marketing_opt_in'=>1]),
    array_replace($yes,['marketing_opt_in'=>'true']), array_replace($yes,['marketing_opt_in'=>false]),
    array_replace($yes,['marketing_consent_version'=>'stale']), array_replace($yes,['marketing_consent_version'=>[$version]])] as $no) {
    cartAssert(!brvtalMarketingCheckoutIntent($no,true),'absent, malformed or stale consent rejected');
}
cartAssert(brvtalMarketingCheckoutIntent($yes,true) && !brvtalMarketingCheckoutIntent($yes,false),
    'explicit exact-version consent requires authenticated session');
$make = static fn(string $key): array => ['lines'=>[['ticket_type_id'=>60,'quantity'=>1]],
    'method'=>'CARD','idempotency_key'=>str_repeat($key,3)];
$count = static fn(): int => (int)$db->query('SELECT COUNT(*) FROM marketing_consents')->fetchColumn();
$purchase = static fn(int $buyer, string $key, bool $optIn): array =>
    brvtal_public_ticket_checkout_prepare($db,6,$buyer,$make($key),$optIn);
cartAssert($purchase(70,'no-optin-',false)['order_id']>0 && $count()===0,'unchecked purchase creates no grant');
cartAssert($purchase(71,'guest-optin-',true)['order_id']>0 && $count()===0,'guest email cannot authorize');
cartAssert($purchase(72,'unverified-',true)['order_id']>0 && $count()===0,'unverified account cannot authorize');
cartAssert(brvtalMarketingCheckoutEmail($db,73)===null,'blocked identity is ineligible');
$granted = $purchase(70,'yes-optin-',true);
$grant = $db->query('SELECT * FROM marketing_consents')->fetch();
cartAssert($granted['order_id']>0 && $count()===1 && $grant['email']==='verified@example.test'
    && $grant['consent_version']===$version && $grant['origin']==='checkout'
    && $grant['granted_at_utc']!==null && preg_match('/^[a-f0-9]{64}$/D',$grant['unsubscribe_hash']),
    'checked purchase records a versioned independent grant');
cartAssert(!array_key_exists('unsubscribe_hash',$granted) && !array_key_exists('marketing_opt_in',$granted),
    'no consent token or metadata in checkout response');
cartAssert($purchase(70,'dup-optin-',true)['order_id']>0 && $count()===1,'active duplicate does not block another order');
$db->exec("UPDATE marketing_consents SET revoked_at_utc=UTC_TIMESTAMP(6),active_slot=NULL");
cartAssert($purchase(70,'yes-optin-',true)===$granted && $count()===1
    && !brvtalMarketingConsentContactable($db,'verified@example.test'),'old order replay cannot undo withdrawal');
$singleOptIn = brvtal_public_ticket_checkout_prepare($db,6,70,
    ['ticket_type_id'=>60,'quantity'=>1,'method'=>'CARD','idempotency_key'=>str_repeat('single-optin-',2)],true);
cartAssert($singleOptIn['order_id']>0 && $count()===2
    && brvtalMarketingConsentContactable($db,'verified@example.test'),'new explicit purchase can regrant');
$db->exec("UPDATE marketing_consents SET revoked_at_utc=UTC_TIMESTAMP(6),active_slot=NULL WHERE active_slot=1");
$db->exec("CREATE TRIGGER marketing_checkout_fail BEFORE INSERT ON marketing_consents FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
$failedGrant = $purchase(70,'failed-optin-',true);
cartAssert($failedGrant['order_id']>0 && $count()===2 && !$db->inTransaction()
    && (int)$db->query('SELECT COUNT(*) FROM ticket_payment_attempts WHERE order_id='.(int)$failedGrant['order_id'])->fetchColumn()===1,
    'marketing failure preserves committed order and payment preparation');
$db->exec('DROP TRIGGER marketing_checkout_fail');
putenv('BRVTAL_INTEGRATION_TESTS=0');
try {
    cartAssert(!brvtalMarketingCheckoutEnabled($db),'disabled by default');
    brvtalMarketingCheckoutAfterOrder($db,70,'mock');
    cartAssert($count()===2,'outside integration mode never writes marketing ledger');
} finally { putenv('BRVTAL_INTEGRATION_TESTS=1'); }
brvtalMarketingCheckoutAfterOrder($db,70,'production');
cartAssert($count()===2,'non-mock payment never writes marketing ledger');

// Disposable schema only: an older deployment without the additive columns still sells.
$db->exec('ALTER TABLE event_ticket_types DROP COLUMN min_per_order, DROP COLUMN max_per_order');
$db->exec('ALTER TABLE events DROP COLUMN max_per_buyer');
$legacy = brvtal_public_ticket_checkout_offers($db,3);
cartAssert(!empty($legacy['offers']) && array_key_exists('max_per_buyer', $legacy)
    && $legacy['max_per_buyer'] === null, 'legacy schema remains available');
cartAssert(array_key_exists('max_per_order', $legacy['offers'][0])
    && $legacy['offers'][0]['max_per_order'] === null, 'legacy type limit stays null');

echo "BRVTAL_MARKED_DATABASE_PASS: ticketing-checkout-cart.php\n";

echo "BRVTAL #1929 cart: multi-type orders, holds, idempotency, capacity and rollback passed.\n";
