<?php
declare(strict_types=1);

require_once __DIR__ . '/ticketing_inventory.php';
require_once __DIR__ . '/ticketing_wompi_client.php';
require_once __DIR__ . '/ticketing_stages.php';
require_once __DIR__ . '/ticketing_waitlist.php';
require_once __DIR__ . '/ticketing_promos.php';
require_once __DIR__ . '/public_contact.php';
/** Optional fixture-only module: legacy and ordinary checkouts never load it. */
function brvtal_public_ticket_checkout_marketing_load(): bool
{
    if (getenv('BRVTAL_INTEGRATION_TESTS') !== '1'
        || getenv('BRVTAL_TICKET_WOMPI_TESTING') !== '1'
        || getenv('BRVTAL_TICKET_WOMPI_MODE') !== 'mock'
        || !is_file(__DIR__ . '/marketing_consent.php')) {
        return false;
    }
    try {
        require_once __DIR__ . '/marketing_consent.php';
        return true;
    } catch (Throwable) {
        return false;
    }
}

/** Shared fixed-window status budget; never keyed by token or buyer identity. */
function brvtalTicketStatusBudget(array $config, string $scope, ?string $path = null, ?int $now = null): array
{
    $unavailable = ['allowed' => false, 'status' => 503, 'retry_after' => 60];
    $policy = $config['ticketing']['status_rate_limit'] ?? [];
    if (!is_array($policy) || !in_array($scope, ['order', 'checkout'], true)) {
        return $unavailable;
    }
    $window = $policy['window_seconds'] ?? 60;
    $origin = $policy['origin_limit'] ?? 60;
    $global = $policy['global_limit'] ?? 1200;
    if (!is_int($window) || $window < 10 || $window > 300
        || !is_int($origin) || $origin < 1 || $origin > 400
        || !is_int($global) || $global < $origin || $global > 4000) {
        return $unavailable;
    }
    $now ??= time();
    if ($now < 1) {
        return $unavailable;
    }
    $path ??= dirname(__DIR__) . '/storage/rate_limits/ticket-status.json';
    try {
        $key = hash_hmac(
            'sha256',
            'ticket-status:' . $scope . ':' . brvtal_contact_resolve_client_ip($config),
            brvtal_contact_secret($config)
        );
        $lock = brvtal_rate_limit_store_open_lock($path);
        if (!$lock) {
            return $unavailable;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return $unavailable;
            }
            $state = ['start' => $now, 'total' => 0, 'buckets' => []];
            if (is_file($path)) {
                $raw = @file_get_contents($path, false, null, 0, 400001);
                if (!is_string($raw) || strlen($raw) > 400000) {
                    return $unavailable;
                }
                $saved = json_decode($raw, true);
                if (!is_array($saved) || !is_int($saved['start'] ?? null)
                    || $saved['start'] < 1 || $saved['start'] > $now
                    || !is_int($saved['total'] ?? null) || $saved['total'] < 0
                    || $saved['total'] > 4000 || !is_array($saved['buckets'] ?? null)
                    || count($saved['buckets']) > 4000) {
                    return $unavailable;
                }
                if ($now - $saved['start'] < $window) {
                    $sum = 0;
                    foreach ($saved['buckets'] as $hash => $count) {
                        if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)
                            || !is_int($count) || $count < 1 || $count > 400) {
                            return $unavailable;
                        }
                        $sum += $count;
                    }
                    if ($sum !== $saved['total']) {
                        return $unavailable;
                    }
                    $state = $saved;
                }
            }
            $count = $state['buckets'][$key] ?? 0;
            if ($count >= $origin || $state['total'] >= $global) {
                return ['allowed' => false, 'status' => 429,
                    'retry_after' => max(1, $state['start'] + $window - $now)];
            }
            $state['buckets'][$key] = $count + 1;
            $state['total']++;
            $encoded = json_encode($state, JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded) || !brvtal_rate_limit_store_atomic_replace($path, $encoded)) {
                return $unavailable;
            }
            return ['allowed' => true, 'status' => 200, 'retry_after' => 0];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    } catch (Throwable) {
        return $unavailable;
    }
}

/** Reject before order lookup or reconciliation, independent of login/CAPTCHA. */
function brvtalTicketStatusRequireBudget(string $scope): void
{
    global $config;
    $limit = brvtalTicketStatusBudget($config, $scope);
    if (!$limit['allowed']) {
        json_response(
            ['ok' => false, 'error' => $limit['status'] === 429 ? 'RATE_LIMITED' : 'ORDER_UNAVAILABLE'],
            $limit['status'],
            ['Retry-After' => (string)$limit['retry_after']]
        );
    }
}

/** Monetary snapshots are integer COP. Never trust a DOM/form price. */
function brvtal_ticket_checkout_price(mixed $price, int $quantity): int
{
    if (!is_numeric($price) || $quantity < 1 || $quantity > 20
        || (float)$price !== (float)(int)$price || (int)$price < 1
        || (int)$price > intdiv(10000000, $quantity)) {
        throw new DomainException('CHECKOUT_PRICE_INVALID');
    }
    return (int)$price * $quantity;
}

/** Public display data, derived from T05 inventory; no source schema => no sale. */
function brvtal_public_ticket_checkout_offers(PDO $db, int $eventId): array
{
    try {
        $settings = brvtal_ticket_wompi_config(); // Default disabled, NEVER live.
        // Optional additive columns: old schemas still expose their existing stock.
        $columns = $db->query("SELECT CONCAT(TABLE_NAME,'.',COLUMN_NAME)
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND ((TABLE_NAME='events' AND COLUMN_NAME='max_per_buyer')
            OR (TABLE_NAME='event_ticket_types' AND COLUMN_NAME IN ('min_per_order','max_per_order')))")
            ->fetchAll(PDO::FETCH_COLUMN);
        $eventLimit = in_array('events.max_per_buyer', $columns, true) ? ',e.max_per_buyer' : '';
        $typeLimits = '';
        foreach (['min_per_order','max_per_order'] as $column) {
            if (in_array('event_ticket_types.'.$column, $columns, true)) {
                $typeLimits .= ',t.'.$column;
            }
        }
        $q = $db->prepare('SELECT e.id,e.status,e.event_date,e.published_at' . $eventLimit . ',
            c.capacity AS event_capacity FROM events e
            JOIN ticket_inventory_events c ON c.event_id=e.id WHERE e.id=?');
        $q->execute([$eventId]);
        $event = $q->fetch(PDO::FETCH_ASSOC);
        if (!$event || (int)$event['event_capacity'] < 1) return [];
        $q = $db->prepare('SELECT t.id,t.name,t.price,t.currency,t.status,
            t.available_from,t.available_until,c.capacity' . $typeLimits . '
            FROM event_ticket_types t JOIN ticket_inventory_types c ON c.ticket_type_id=t.id
            WHERE t.event_id=? ORDER BY t.sort_order,t.id LIMIT 30');
        $q->execute([$eventId]);
        $now = brvtal_ticket_inventory_now();
        $utc = $now->format('Y-m-d H:i:s.u');
        $eventUsage = brvtal_ticket_inventory_usage($db,$eventId,0,$utc);
        $eventFree = (int)$event['event_capacity'] - array_sum($eventUsage);
        $offers = [];
        $inviteMode = brvtal_waitlist_offers_enabled();
        // Display the same stage price as checkout instead of the legacy type
        // price. The final checkout re-quotes under the Event mutex.
        $stageTable = (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ticket_type_stages'")->fetchColumn();
        $stageLookup = $stageTable ? $db->prepare('SELECT code,price_cop,cumulative_capacity,
            opens_at_local,closes_at_local FROM ticket_type_stages
            WHERE event_id=? AND ticket_type_id=?') : null;
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $type) {
            if (!brvtal_ticket_inventory_saleable($event,$type,$now)
                || (int)$type['capacity'] < 1) continue;
            try {
                $price = brvtal_ticket_checkout_price($type['price'],1);
            } catch (DomainException) {
                continue;
            }
            $usage = brvtal_ticket_inventory_usage($db,$eventId,(int)$type['id'],$utc);
            $free = min($eventFree,(int)$type['capacity'] - array_sum($usage));
            if ($stageLookup !== null) {
                $stageLookup->execute([$eventId,(int)$type['id']]);
                $stages = $stageLookup->fetchAll(PDO::FETCH_ASSOC);
                if ($stages) {
                    foreach ($stages as &$stage) {
                        $stage['price_cop'] = (int)$stage['price_cop'];
                        $stage['cumulative_capacity'] = (int)$stage['cumulative_capacity'];
                    }
                    unset($stage);
                    try {
                        $quote = brvtalTicketStageQuote($stages,array_sum($usage),
                            1,max(0,$free),$now);
                        $price = $quote['unit_price_cop'];
                        $free = min($free,$quote['available']);
                    } catch (DomainException) {
                        if (!$inviteMode) continue;
                        $free = 0; // Invitation only; no payment quote is promised.
                    }
                }
            }
            if ($free < 1 && !$inviteMode) continue;
            $offers[] = [
                'id'=>(int)$type['id'], 'title'=>(string)$type['name'],
                'price_cop'=>$price, 'available'=>max(0,min(20,$free)),
                'invite_only'=>$free < 1,
                'min_per_order'=>isset($type['min_per_order']) ? (int)$type['min_per_order'] : null,
                'max_per_order'=>isset($type['max_per_order']) ? (int)$type['max_per_order'] : null,
            ];
        }
        return $offers ? ['offers'=>$offers, 'methods'=>$settings['methods'],
            'invite_mode'=>$inviteMode,
            'max_per_buyer'=>isset($event['max_per_buyer']) ? (int)$event['max_per_buyer'] : null] : [];
    } catch (Throwable) {
        return []; // Missing schema, disabled merchant, query errors: legacy stays intact.
    }
}

/**
 * A configured stage is the authoritative price for new orders. The event row
 * mutex serializes stage selection with T05 inventory holds and price snapshots.
 * Missing stage tables preserve legacy pricing until the additive migration runs.
 */
function brvtal_public_ticket_checkout_stage_quote(
    PDO $db, int $eventId, int $typeId, int $quantity,
    ?DateTimeImmutable $clock = null, int $offeredUnit = 0
): ?array {
    if (!$db->inTransaction()) throw new LogicException('STAGE_TRANSACTION_REQUIRED');
    $q = $db->prepare('SELECT id FROM events WHERE id=? FOR UPDATE');
    $q->execute([$eventId]);
    if (!$q->fetchColumn()) throw new DomainException('CHECKOUT_UNAVAILABLE');
    $q = $db->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ticket_type_stages'");
    if ((int)$q->fetchColumn() === 0) return null;
    $q = $db->prepare('SELECT code,price_cop,cumulative_capacity,opens_at_local,closes_at_local
        FROM ticket_type_stages WHERE event_id=? AND ticket_type_id=? FOR UPDATE');
    $q->execute([$eventId,$typeId]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return null;
    foreach ($rows as &$row) {
        $row['price_cop'] = (int)$row['price_cop'];
        $row['cumulative_capacity'] = (int)$row['cumulative_capacity'];
    }
    unset($row);
    $q = $db->prepare('SELECT capacity FROM ticket_inventory_events
        WHERE event_id=? FOR UPDATE');
    $q->execute([$eventId]);
    $eventCap = $q->fetchColumn();
    $q = $db->prepare('SELECT capacity FROM ticket_inventory_types
        WHERE event_id=? AND ticket_type_id=? FOR UPDATE');
    $q->execute([$eventId,$typeId]);
    $typeCap = $q->fetchColumn();
    if ($eventCap === false || $typeCap === false) {
        throw new DomainException('CHECKOUT_UNAVAILABLE');
    }
    $now = brvtal_ticket_inventory_now($clock);
    $utc = $now->format('Y-m-d H:i:s.u');
    $eventUsage = brvtal_ticket_inventory_usage($db,$eventId,0,$utc);
    $typeUsage = brvtal_ticket_inventory_usage($db,$eventId,$typeId,$utc);
    // A verified token converts this same T28 offered unit into a T05 hold.
    // Restore one slot only for pricing; invalid tokens roll the entire tx back.
    if ($offeredUnit < 0 || $offeredUnit > 1) {
        throw new InvalidArgumentException('CHECKOUT_OFFER_COUNT');
    }
    $used = array_sum($typeUsage) - $offeredUnit;
    $free = min((int)$eventCap - array_sum($eventUsage) + $offeredUnit,
        (int)$typeCap - array_sum($typeUsage) + $offeredUnit);
    return brvtalTicketStageQuote($rows,max(0,$used),$quantity,max(0,$free),$now);
}

/** Transactional UI adapter: same idempotency key => one order + one hold. */
function brvtal_public_ticket_checkout_cart_lines(mixed $lines): array
{
    if (!is_array($lines) || !array_is_list($lines) || $lines === [] || count($lines) > 10) {
        throw new InvalidArgumentException('INVALID_CHECKOUT');
    }
    $byType = [];
    foreach ($lines as $line) {
        if (!is_array($line) || array_is_list($line) || count($line) !== 2
            || !is_int($line['ticket_type_id'] ?? null) || $line['ticket_type_id'] < 1
            || !is_int($line['quantity'] ?? null) || $line['quantity'] < 1 || $line['quantity'] > 20
            || isset($byType[$line['ticket_type_id']])) {
            throw new InvalidArgumentException('INVALID_CHECKOUT');
        }
        $byType[$line['ticket_type_id']] = $line['quantity'];
    }
    if (array_sum($byType) > 20) throw new InvalidArgumentException('INVALID_CHECKOUT');
    ksort($byType);
    return $byType;
}

/**
 * #1929 cart: one order with one item and one T05 hold per ticket type, in ONE
 * transaction. Prices and availability come from the server; a retry with the same
 * idempotency key must carry exactly the same lines. Promo codes and waitlist
 * invitations stay single-type and use brvtal_public_ticket_checkout_prepare().
 */
/** Public purchase limits are evaluated only for a new order under the Event mutex. */
final class BrvtalCheckoutPurchaseLimit extends DomainException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('PURCHASE_LIMIT');
    }
}

/** Count each web purchase once: paid items OR unexpired paid holds on pending orders. */
function brvtal_public_ticket_checkout_buyer_usage(PDO $db, int $eventId, int $buyerId): int
{
    $q = $db->prepare('SELECT email FROM ticket_buyers WHERE id=? FOR UPDATE');
    $q->execute([$buyerId]);
    $email = strtolower(trim((string)$q->fetchColumn()));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new DomainException('CHECKOUT_UNAVAILABLE');
    }
    // A web payment is distinguishable from staff/POS orders (which never
    // manufacture Wompi attempts). Courtesy holds do not count as web purchases.
    $web = " AND EXISTS (SELECT 1 FROM ticket_payment_attempts p
        WHERE p.order_id=o.id AND p.provider='wompi')";
    $paid = brvtal_ticket_inventory_scalar($db,
        "SELECT COALESCE(SUM(i.quantity),0) FROM ticket_order_items i
         JOIN ticket_orders o ON o.id=i.order_id JOIN ticket_buyers b ON b.id=o.buyer_id
         WHERE o.event_id=? AND BINARY LOWER(TRIM(b.email))=BINARY ?
           AND o.status='paid'" . $web . " AND NOT EXISTS
         (SELECT 1 FROM ticket_inventory_holds h WHERE h.order_id=o.id
           AND h.ticket_type_id=i.ticket_type_id AND h.kind='courtesy')",
        [$eventId, $email]);
    $held = brvtal_ticket_inventory_scalar($db,
        "SELECT COALESCE(SUM(h.quantity),0) FROM ticket_inventory_holds h
         JOIN ticket_orders o ON o.id=h.order_id JOIN ticket_buyers b ON b.id=o.buyer_id
         WHERE o.event_id=? AND BINARY LOWER(TRIM(b.email))=BINARY ?
           AND o.status IN ('draft','pending') AND h.event_id=o.event_id
           AND h.kind='paid' AND h.status='active' AND h.expires_at_utc>UTC_TIMESTAMP(6)
           AND (o.expires_at_utc IS NULL OR o.expires_at_utc>UTC_TIMESTAMP(6))",
        [$eventId, $email]);
    // A full refund is excluded by order status. For a partial refund, only
    // finalized ledger entries with refunded tickets credit the paid quantity.
    $credited = 0;
    try {
        $credited = brvtal_ticket_inventory_scalar($db,
            "SELECT COUNT(*) FROM ticket_refund_entries x
             JOIN ticket_refunds r ON r.id=x.refund_id AND r.status='refunded'
             JOIN ticket_entries e ON e.id=x.entry_id AND e.status='refunded'
             JOIN ticket_order_items i ON i.id=e.order_item_id AND i.order_id=r.order_id
             JOIN ticket_orders o ON o.id=r.order_id JOIN ticket_buyers b ON b.id=o.buyer_id
             WHERE o.event_id=? AND BINARY LOWER(TRIM(b.email))=BINARY ?
               AND r.event_id=o.event_id AND o.status='paid'" . $web,
            [$eventId, $email]);
    } catch (PDOException $error) {
        // Additive refund schema may not yet exist; never grant guessed credits.
        if ((int)($error->errorInfo[1] ?? 0) !== 1146) throw $error;
    }
    return max(0, $paid - $credited) + $held;
}

function brvtal_public_ticket_checkout_enforce_limits(
    PDO $db, int $eventId, int $buyerId, array $event, array $types, array $lines
): void {
    $limits = [];
    foreach ($types as $typeId => $type) {
        $limits[$typeId] = [
            'min_per_order' => isset($type['min_per_order']) ? (int)$type['min_per_order'] : null,
            'max_per_order' => isset($type['max_per_order']) ? (int)$type['max_per_order'] : null,
        ];
    }
    $max = isset($event['max_per_buyer']) ? (int)$event['max_per_buyer'] : null;
    $usage = $max === null ? 0 : brvtal_public_ticket_checkout_buyer_usage($db, $eventId, $buyerId);
    $result = brvtal_ticket_inventory_purchase_limits($limits, $lines, $max, $usage);
    if (!$result['allowed']) {
        throw new BrvtalCheckoutPurchaseLimit($result['reason']);
    }
}

/** Load optional T26 only when a referral is explicitly supplied. */
function brvtal_public_ticket_checkout_referral_code(mixed $raw): ?string
{
    if (!is_string($raw)) return null;
    require_once __DIR__ . '/ticketing_promoters.php';
    return brvtalPromoterCode($raw);
}

/**
 * T26: accept an explicit public referral alias, not a tracking identity.
 * The current checkout JS posts to location.pathname; a same-origin event
 * Referer can carry the original ?ref without any cookie or session storage.
 * Never read other URL parameters into the order or log the Referer.
 */
function brvtal_public_ticket_checkout_referral(array $body, array $query, array $server): ?string
{
    if (array_key_exists('ref', $body)) {
        return brvtal_public_ticket_checkout_referral_code($body['ref']);
    }
    if (array_key_exists('ref', $query)) {
        return brvtal_public_ticket_checkout_referral_code($query['ref']);
    }
    $referer = $server['HTTP_REFERER'] ?? '';
    $host = $server['HTTP_HOST'] ?? '';
    $uri = $server['REQUEST_URI'] ?? '';
    if (!is_string($referer) || strlen($referer) > 4096 || !is_string($host) || $host === ''
        || !is_string($uri) || $uri === '') return null;
    $url = parse_url($referer);
    if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || isset($url['user']) || isset($url['pass'])
        || !isset($url['host'], $url['path'], $url['query'])) return null;
    $originHost = strtolower($url['host'] . (isset($url['port']) ? ':'.$url['port'] : ''));
    if ($originHost !== strtolower($host) || $url['path'] !== parse_url($uri, PHP_URL_PATH)) return null;
    $selected = null;
    foreach (explode('&', $url['query']) as $pair) {
        [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
        if (urldecode($key) !== 'ref') continue;
        $code = brvtal_public_ticket_checkout_referral_code(urldecode($value));
        if ($code !== null) $selected = $code;
    }
    return $selected;
}

/** First order only, before T07: holds reference the same frozen order.
 * Keep T26 dormant outside the existing disposable/mock contract.
 */
function brvtal_public_ticket_checkout_attribute(PDO $db, int $orderId, mixed $raw, array $settings): void
{
    if (($settings['mode'] ?? '') !== 'mock' || getenv('BRVTAL_INTEGRATION_TESTS') !== '1'
        || !is_string($raw)) return;
    $code = brvtal_public_ticket_checkout_referral_code($raw);
    if ($code !== null) brvtalPromoterAttribute($db, $orderId, [$code]);
}

/**
 * #1929 cart: validate `lines` as 1..10 distinct ticket types with 1..20 units each and
 * at most 20 units in total. Returns lines sorted by ticket type id (canonical order).
 */
function brvtal_public_ticket_checkout_prepare_cart(PDO $db, int $eventId, int $buyerId, array $input, bool $marketingOptIn = false): array
{
    $key = $input['idempotency_key'] ?? null;
    $method = $input['method'] ?? null;
    if ($buyerId < 1 || $eventId < 1 || count($input) !== (3 + (int)array_key_exists('ref', $input))
        || !is_string($key) || !preg_match('/^[A-Za-z0-9:_-]{16,128}$/D', $key) || !is_string($method)) {
        throw new InvalidArgumentException('INVALID_CHECKOUT');
    }
    $lines = brvtal_public_ticket_checkout_cart_lines($input['lines'] ?? null);
    $settings = brvtal_ticket_wompi_config();
    if (!in_array($method, $settings['methods'], true)) {
        throw new InvalidArgumentException('INVALID_CHECKOUT_METHOD');
    }
    $digest = hash('sha256', 't13|' . $buyerId . '|' . $eventId . '|' . $key);
    if ($db->inTransaction()) throw new LogicException('CHECKOUT_TRANSACTION_ALREADY_ACTIVE');
    brvtal_public_ticket_checkout_fast_locks($db);
    $db->beginTransaction();
    try {
        // Event row FIRST: the same global mutex order as T05 holds.
        $lock = $db->prepare('SELECT * FROM events WHERE id=? FOR UPDATE');
        $lock->execute([$eventId]);
        $event = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$event) throw new DomainException('CHECKOUT_UNAVAILABLE');
        $q = $db->prepare('SELECT id,status,event_id,buyer_id,expires_at_utc,total_cop FROM ticket_orders
            WHERE checkout_key_hash=? FOR UPDATE');
        $q->execute([$digest]);
        $prior = $q->fetch(PDO::FETCH_ASSOC);
        if ($prior && ((int)$prior['buyer_id'] !== $buyerId || (int)$prior['event_id'] !== $eventId
            || !in_array($prior['status'], ['draft','pending'], true))) {
            throw new DomainException('CHECKOUT_RETRY_CONFLICT');
        }
        if ($prior && (string)($prior['expires_at_utc'] ?? '') !== ''
            && (string)$prior['expires_at_utc'] <= gmdate('Y-m-d H:i:s')) {
            throw new DomainException('CHECKOUT_EXPIRED');
        }
        if ($prior) {
            // A retry binds the original immutable snapshot and the exact same lines.
            $orderId = (int)$prior['id'];
            $q = $db->prepare('SELECT ticket_type_id,quantity,unit_price_cop,subtotal_cop
                FROM ticket_order_items WHERE order_id=? ORDER BY ticket_type_id');
            $q->execute([$orderId]);
            $saved = [];
            $total = 0;
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $qty = (int)$item['quantity'];
                if (brvtal_ticket_checkout_price($item['unit_price_cop'], $qty) !== (int)$item['subtotal_cop']) {
                    throw new DomainException('CHECKOUT_RETRY_CONFLICT');
                }
                $saved[(int)$item['ticket_type_id']] = $qty;
                $total += (int)$item['subtotal_cop'];
            }
            if ($saved !== $lines || $total !== (int)$prior['total_cop']) {
                throw new DomainException('CHECKOUT_RETRY_CONFLICT');
            }
            brvtalPromoRejectUncodedReplay($db, $orderId);
        } else {
            $typeQuery = $db->prepare('SELECT * FROM event_ticket_types
                WHERE id=? AND event_id=?');
            $items = [];
            $types = [];
            $total = 0;
            foreach ($lines as $typeId => $quantity) {
                $typeQuery->execute([$typeId, $eventId]);
                $type = $typeQuery->fetch(PDO::FETCH_ASSOC);
                if (!$type || $type['currency'] !== 'COP') throw new DomainException('CHECKOUT_UNAVAILABLE');
                $types[$typeId] = $type;
                // The same transactional stage quote applies to each cart line.
                $quote = brvtal_public_ticket_checkout_stage_quote($db, $eventId, $typeId, $quantity);
                $price = $quote['unit_price_cop'] ?? $type['price'];
                $subtotal = brvtal_ticket_checkout_price($price, $quantity);
                $items[] = [$typeId, mb_substr((string)$type['name'], 0, 120), $quantity, (int)$price, $subtotal];
                $total += $subtotal;
            }
            brvtal_public_ticket_checkout_enforce_limits($db, $eventId, $buyerId, $event, $types, $lines);
            if ($total > 10000000) throw new DomainException('CHECKOUT_UNAVAILABLE');
            $q = $db->prepare("INSERT INTO ticket_orders
                (public_id,buyer_id,event_id,checkout_key_hash,status,currency,total_cop,expires_at_utc)
                VALUES (?,?,?,?,'draft','COP',?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE))");
            $q->execute([random_bytes(16), $buyerId, $eventId, $digest, $total]);
            $orderId = (int)$db->lastInsertId();
            $insert = $db->prepare("INSERT INTO ticket_order_items
                (order_id,event_id,ticket_type_id,ticket_name_snapshot,quantity,
                 unit_price_cop,subtotal_cop,currency) VALUES (?,?,?,?,?,?,?,'COP')");
            foreach ($items as [$typeId, $name, $quantity, $price, $subtotal]) {
                $insert->execute([$orderId, $eventId, $typeId, $name, $quantity, $price, $subtotal]);
            }
            brvtal_public_ticket_checkout_attribute($db, $orderId, $input['ref'] ?? null, $settings);
        }
        foreach ($lines as $typeId => $quantity) {
            try {
                // Matching idempotent retries reuse the existing holds.
                brvtal_ticket_inventory_hold($db, $orderId, $typeId, $quantity);
            } catch (DomainException $error) {
                if ($prior && $error->getMessage() === 'INVENTORY_HOLD_CONFLICT') {
                    throw new DomainException('CHECKOUT_EXPIRED', 0, $error);
                }
                throw $error;
            }
        }
        $checkout = brvtal_ticket_wompi_prepare($db, $buyerId, $orderId, $key, $method, $settings);
        $db->commit();
        if (!$prior && $marketingOptIn && brvtal_public_ticket_checkout_marketing_load()) {
            brvtalMarketingCheckoutAfterOrder($db, $buyerId, $settings['mode']);
        }
        return ['order_id'=>$orderId, 'checkout'=>$checkout];
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (in_array((int)($e->errorInfo[1] ?? 0), [1062, 1213, 1205], true)
            || (string)$e->getCode() === '40001') {
            throw new DomainException('CHECKOUT_RETRYABLE', 0, $e);
        }
        throw $e;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function brvtal_public_ticket_checkout_prepare(PDO $db, int $eventId, int $buyerId, array $input, bool $marketingOptIn = false): array
{
    if (array_key_exists('lines', $input)) {
        return brvtal_public_ticket_checkout_prepare_cart($db, $eventId, $buyerId, $input, $marketingOptIn);
    }
    $typeId = $input['ticket_type_id'] ?? null;
    $quantity = $input['quantity'] ?? null;
    $key = $input['idempotency_key'] ?? null;
    $method = $input['method'] ?? null;
    $withPromo = array_key_exists('promo_code',$input);
    $promoCode = $withPromo ? $input['promo_code'] : null;
    $withOffer = array_key_exists('waitlist_token', $input);
    $offerToken = $withOffer ? $input['waitlist_token'] : null;
    if ($buyerId < 1 || $eventId < 1 || !is_int($typeId) || $typeId < 1
        || !is_int($quantity) || $quantity < 1 || $quantity > 20
        || !is_string($key) || !preg_match('/^[A-Za-z0-9:_-]{16,128}$/D',$key)
        || !is_string($method) || count($input) !== (4 + (int)$withOffer + (int)$withPromo + (int)array_key_exists('ref', $input))
        || ($withPromo && ($withOffer || !is_string($promoCode) ||
            !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{7,31}$/D',strtoupper(trim($promoCode)))))
        || ($withOffer && ($quantity !== 1 || !is_string($offerToken)
            || preg_match('/^[A-Za-z0-9_-]{43}$/D', $offerToken) !== 1))) {
        throw new InvalidArgumentException('INVALID_CHECKOUT');
    }
    if ($withOffer && !brvtal_waitlist_offers_enabled()) {
        throw new DomainException('WAITLIST_OFFERS_DISABLED');
    }
    // D-063: preparation only on isolated disposable DB until the owner
    // completes the privacy/go-live gate; no real coupon payments are enabled.
    if ($withPromo) brvtalPromoSynthetic($db);
    $settings = brvtal_ticket_wompi_config();
    if ($withPromo && $settings['mode'] === 'production') {
        throw new DomainException('PROMOS_NOT_ENABLED');
    }
    if (!in_array($method,$settings['methods'],true)) {
        throw new InvalidArgumentException('INVALID_CHECKOUT_METHOD');
    }
    $digest = hash('sha256','t13|'.$buyerId.'|'.$eventId.'|'.$key);
    if ($db->inTransaction()) throw new LogicException('CHECKOUT_TRANSACTION_ALREADY_ACTIVE');
    $promoBreakdown = null; // Defined on both first purchase and idempotent replay.
    brvtal_public_ticket_checkout_fast_locks($db);
    $db->beginTransaction();
    try {
        // T05/Event mutex FIRST for every checkout, before an order/idempotency
        // lock. Stage pricing and inventory holds must share the same lock order.
        $lock = $db->prepare('SELECT * FROM events WHERE id=? FOR UPDATE');
        $lock->execute([$eventId]);
        $event = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$event) {
            throw new DomainException('CHECKOUT_UNAVAILABLE');
        }
        $q = $db->prepare('SELECT id,status,event_id,buyer_id,expires_at_utc,total_cop FROM ticket_orders
            WHERE checkout_key_hash=? FOR UPDATE');
        $q->execute([$digest]);
        $prior = $q->fetch(PDO::FETCH_ASSOC);
        if ($prior && ((int)$prior['buyer_id'] !== $buyerId
            || (int)$prior['event_id'] !== $eventId
            || !in_array($prior['status'],['draft','pending'],true))) {
            throw new DomainException('CHECKOUT_RETRY_CONFLICT');
        }
        if ($prior && (string)($prior['expires_at_utc'] ?? '') !== ''
            && (string)$prior['expires_at_utc'] <= gmdate('Y-m-d H:i:s')) {
            throw new DomainException('CHECKOUT_EXPIRED');
        }
        $q = $db->prepare('SELECT * FROM event_ticket_types WHERE id=? AND event_id=?');
        $q->execute([$typeId,$eventId]);
        $type = $q->fetch(PDO::FETCH_ASSOC);
        if (!$type || $type['currency'] !== 'COP') {
            throw new DomainException('CHECKOUT_UNAVAILABLE');
        }
        if ($prior) {
            // A retry binds the original immutable price snapshot, not a new
            // stage/clock or the current editorial ticket price.
            $orderId = (int)$prior['id'];
            $q = $db->prepare('SELECT ticket_type_id,quantity,unit_price_cop,subtotal_cop
                FROM ticket_order_items WHERE order_id=?');
            $q->execute([$orderId]);
            $items = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($items)!==1 || (int)$items[0]['ticket_type_id']!==$typeId
                || (int)$items[0]['quantity']!==$quantity) {
                throw new DomainException('CHECKOUT_RETRY_CONFLICT');
            }
            $subtotal = brvtal_ticket_checkout_price($items[0]['unit_price_cop'],$quantity);
            if ((int)$items[0]['subtotal_cop'] !== $subtotal) {
                throw new DomainException('CHECKOUT_RETRY_CONFLICT');
            }
            $total = (int)$prior['total_cop'];
            if ($withPromo) {
                // A retry uses the immutable redemption, NOT current rule/price.
                $q = $db->prepare('SELECT code_digest,buyer_id,event_id,ticket_type_id,
                    quantity,subtotal_cop,discount_cop,total_cop,campaign_key
                    FROM ticket_promo_redemptions WHERE order_id=?');
                $q->execute([$orderId]);
                $savedPromo=$q->fetch(PDO::FETCH_ASSOC);
                if (!$savedPromo || !hash_equals((string)$savedPromo['code_digest'],
                        brvtalPromoDigest($promoCode))
                    || (int)$savedPromo['buyer_id']!==$buyerId
                    || (int)$savedPromo['event_id']!==$eventId
                    || (int)$savedPromo['ticket_type_id']!==$typeId
                    || (int)$savedPromo['quantity']!==$quantity
                    || (int)$savedPromo['subtotal_cop']!==$subtotal
                    || (int)$savedPromo['total_cop']!==$total
                    || (int)$savedPromo['discount_cop']!==$subtotal-$total) {
                    throw new DomainException('CHECKOUT_RETRY_CONFLICT');
                }
                $promoBreakdown=$savedPromo;
            } else {
                // A zero-discount bundle still has a redemption and must not
                // fall through to a payment-provider attempt on retry.
                if ($subtotal !== $total) throw new DomainException('CHECKOUT_RETRY_CONFLICT');
                brvtalPromoRejectUncodedReplay($db,$orderId);
            }
        } else {
            brvtal_public_ticket_checkout_enforce_limits($db, $eventId, $buyerId, $event,
                [$typeId => $type], [$typeId => $quantity]);
            // A first checkout snapshots its configured stage price under the event lock.
            $quote = brvtal_public_ticket_checkout_stage_quote(
                $db,$eventId,$typeId,$quantity,null,$withOffer ? 1 : 0);
            $price = $quote['unit_price_cop'] ?? $type['price'];
            $subtotal = brvtal_ticket_checkout_price($price,$quantity);
            $promoBreakdown = $withPromo
                ? brvtalPromoQuote($db,$eventId,$typeId,$buyerId,$quantity,(int)$price,$promoCode)
                : null;
            $total = $promoBreakdown['total_cop'] ?? $subtotal;
            $q = $db->prepare("INSERT INTO ticket_orders
                (public_id,buyer_id,event_id,checkout_key_hash,status,currency,total_cop,expires_at_utc)
                VALUES (?,?,?,?,'draft','COP',?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 10 MINUTE))");
            $q->execute([random_bytes(16),$buyerId,$eventId,$digest,$total]);
            $orderId = (int)$db->lastInsertId();
            $q = $db->prepare("INSERT INTO ticket_order_items
                (order_id,event_id,ticket_type_id,ticket_name_snapshot,quantity,
                 unit_price_cop,subtotal_cop,currency) VALUES (?,?,?,?,?,?,?,'COP')");
            $q->execute([$orderId,$eventId,$typeId,mb_substr((string)$type['name'],0,120),
                $quantity,(int)$price,$subtotal]);
            brvtal_public_ticket_checkout_attribute($db, $orderId, $input['ref'] ?? null, $settings);
        }
        if ($withPromo && !$prior) {
            // Same transaction as the T05 hold and eventual WOMPI preparation.
            $promoBreakdown=brvtalPromoReserve($db,$orderId,$eventId,$typeId,
                $buyerId,$quantity,(int)$price,$promoCode);
        }
        try {
            if ($withOffer && !$prior) {
                // Consume the invitation only when its hold is successfully
                // created in this SAME transaction; exception rolls back both.
                brvtal_waitlist_redeem_into_hold(
                    $db,$offerToken,$orderId,$buyerId,$typeId);
            } else {
                // Matching idempotent retries reuse the existing paid hold.
                brvtal_ticket_inventory_hold($db,$orderId,$typeId,$quantity);
            }
        } catch (DomainException $error) {
            if ($prior && $error->getMessage() === 'INVENTORY_HOLD_CONFLICT') {
                throw new DomainException('CHECKOUT_EXPIRED', 0, $error);
            }
            throw $error;
        }
        // T07 checks the frozen coupon ledger before signing the net COP.
        // T23 still fails closed outside disposable test DBs (D-063).
        $checkout = brvtal_ticket_wompi_prepare($db, $buyerId, $orderId, $key, $method, $settings);
        $db->commit();
        if (!$prior && $marketingOptIn && brvtal_public_ticket_checkout_marketing_load()) {
            brvtalMarketingCheckoutAfterOrder($db, $buyerId, $settings['mode']);
        }
        $response=['order_id'=>$orderId,'checkout'=>$checkout];
        if ($withPromo) {
            if (!is_array($promoBreakdown)) {
                throw new LogicException('PROMO_SNAPSHOT_MISSING');
            }
            $response['promo_breakdown']=[
                'subtotal_cop'=>(int)$promoBreakdown['subtotal_cop'],
                'discount_cop'=>(int)$promoBreakdown['discount_cop'],
                'total_cop'=>(int)$promoBreakdown['total_cop']
            ];
        }
        return $response;
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        // A concurrent request can win the same idempotency key. The client
        // retries the persisted key after a deadlock or unique-index race.
        if (in_array((int)($e->errorInfo[1] ?? 0), [1062, 1213, 1205], true)
            || (string)$e->getCode() === '40001') {
            throw new DomainException('CHECKOUT_RETRYABLE', 0, $e);
        }
        throw $e;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * #1940: a checkout must fail in seconds, never hang the buyer. A short lock wait turns
 * contention on the event row into MariaDB error 1205, which the callers already map to
 * CHECKOUT_RETRYABLE. Best effort: a server that refuses the setting keeps its default.
 */
function brvtal_public_ticket_checkout_fast_locks(PDO $db): void
{
    try {
        $db->exec('SET SESSION innodb_lock_wait_timeout = 5');
    } catch (Throwable) {
    }
}

/** #1940: log checkout failures by class and code only (no buyer data, no secrets). */
function brvtal_public_ticket_checkout_log(Throwable $error, string $action): void
{
    if (!function_exists('brvtal_log')) return;
    $message = $error->getMessage();
    brvtal_log('TICKET_CHECKOUT_ERROR', 'Public ticket checkout failed', [
        'action' => $action,
        'class' => $error::class,
        'code' => preg_match('/^[A-Z][A-Z0-9_]{2,60}$/D', $message) ? $message : null,
        'driver_code' => $error instanceof PDOException ? (int)($error->errorInfo[1] ?? 0) : null,
    ]);
}

/** #1943 · Consent recorded for buyers who check out without an account. */
const BRVTAL_GUEST_CHECKOUT_CONSENT = 'checkout-v1';

/** Strict guest buyer input: {email, name, consent: true, website: ""} (website is a honeypot). */
function brvtal_public_ticket_checkout_guest_input(mixed $guest): array
{
    require_once __DIR__ . '/buyer_auth.php';
    if (!is_array($guest) || array_is_list($guest) || array_diff(array_keys($guest), ['email','name','consent','website'])) {
        throw new InvalidArgumentException('GUEST_INVALID');
    }
    if (($guest['website'] ?? '') !== '') throw new InvalidArgumentException('GUEST_INVALID');
    $email = brvtalBuyerEmail($guest['email'] ?? null);
    if ($email === null) throw new InvalidArgumentException('GUEST_EMAIL_INVALID');
    $name = is_string($guest['name'] ?? null) ? trim((string)preg_replace('/\s+/u', ' ', $guest['name'])) : '';
    if (mb_strlen($name) < 2 || mb_strlen($name) > 120 || preg_match('/\p{C}/u', $name) === 1) {
        throw new InvalidArgumentException('GUEST_NAME_INVALID');
    }
    if (($guest['consent'] ?? null) !== true) throw new InvalidArgumentException('GUEST_CONSENT_REQUIRED');
    return ['email'=>$email, 'name'=>$name];
}

/**
 * #1943 · The buyer for a checkout without an account: the existing account for this
 * email (never a blocked one) or a new 'guest' with name and consent. Tickets are only
 * ever delivered to this email, so reusing an account does not need its password.
 */
function brvtal_public_ticket_checkout_guest_buyer(PDO $db, array $guest): int
{
    if ($db->inTransaction()) throw new LogicException('GUEST_TRANSACTION_ALREADY_ACTIVE');
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $db->beginTransaction();
        try {
            $q = $db->prepare('SELECT id,status,full_name FROM ticket_buyers WHERE email=? FOR UPDATE');
            $q->execute([$guest['email']]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if ($row['status'] === 'blocked') throw new DomainException('BUYER_BLOCKED');
                if (trim((string)($row['full_name'] ?? '')) === '') {
                    $db->prepare('UPDATE ticket_buyers SET full_name=? WHERE id=?')->execute([$guest['name'], (int)$row['id']]);
                }
                $db->commit();
                return (int)$row['id'];
            }
            $db->prepare("INSERT INTO ticket_buyers(public_id,email,full_name,status,consent_version,consent_recorded_at)
                VALUES (?,?,?,'guest',?,UTC_TIMESTAMP(6))")
                ->execute([random_bytes(16), $guest['email'], $guest['name'], BRVTAL_GUEST_CHECKOUT_CONSENT]);
            $id = (int)$db->lastInsertId();
            $db->commit();
            return $id;
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            // A concurrent first purchase created the same email: read it on the next pass.
            if ((int)($e->errorInfo[1] ?? 0) !== 1062 || $attempt > 0) throw $e;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
    throw new DomainException('CHECKOUT_RETRYABLE');
}

/** #1943 · Without a session there is no CSRF token: only accept requests from this site. */
function brvtal_public_ticket_checkout_same_origin(): bool
{
    $site = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($site !== '') return $site === 'same-origin';
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    return $host !== '' && hash_equals('https://' . strtolower($host), strtolower($origin));
}

/** #1943 · Opaque per-order token (the order's random public_id) for status without a session. */
function brvtal_public_ticket_checkout_order_token(PDO $db, int $orderId): string
{
    $q = $db->prepare('SELECT LOWER(HEX(public_id)) FROM ticket_orders WHERE id=?');
    $q->execute([$orderId]);
    return (string)$q->fetchColumn();
}

/**
 * #1952: when the buyer asks about a still-pending order, ask Wompi directly
 * (server to server) in case the signed webhook was lost. Best effort: any
 * failure keeps the stored status; only a verified APPROVED changes it.
 */
function brvtal_public_ticket_checkout_refreshed_status(PDO $db, mixed $order): ?string
{
    if (!is_array($order)) return null;
    if (!in_array($order['status'], ['draft','pending'], true)) return (string)$order['status'];
    try {
        require_once __DIR__ . '/ticketing_wompi_reconcile.php';
        // Worker and public confirmation share the same lease and due predicate.
        $config = brvtal_ticket_wompi_config();
        $open = $db->prepare("SELECT a.id FROM ticket_payment_attempts a
            LEFT JOIN ticket_wompi_reconcile_claims c ON c.attempt_id=a.id
            WHERE a.order_id=? AND (c.environment IS NULL OR c.environment=?) AND "
            . brvtal_wompi_reconcile_due_sql() . " ORDER BY a.id DESC LIMIT 1");
        $open->execute([(int)$order['id'],$config['mode']]);
        $attempt = $open->fetchColumn();
        if ($attempt !== false) brvtal_wompi_reconcile_attempt($db, (int)$attempt, $config);
        $again = $db->prepare('SELECT status FROM ticket_orders WHERE id=?');
        $again->execute([(int)$order['id']]);
        return (string)$again->fetchColumn();
    } catch (Throwable) {
        return (string)$order['status'];
    }
}

function brvtal_public_ticket_checkout_state_by_token(PDO $db, int $eventId, string $token): string
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $token)) return 'unverified';
    $q = $db->prepare('SELECT id,status FROM ticket_orders WHERE public_id=UNHEX(?) AND event_id=? LIMIT 1');
    $q->execute([$token, $eventId]);
    return match (brvtal_public_ticket_checkout_refreshed_status($db, $q->fetch(PDO::FETCH_ASSOC))) {
        'paid' => 'approved', 'failed' => 'failed', 'cancelled' => 'cancelled',
        'draft','pending' => 'pending', default => 'unverified',
    };
}

/** Only verified database state (signed T08 webhook or #1952 Wompi API check) is authoritative. */
function brvtal_public_ticket_checkout_state(PDO $db, int $eventId, int $buyerId, int $orderId): string
{
    // Numeric order IDs require the authenticated buyer's canonical account scope.
    // The independent opaque-token route does not use this session capability.
    if ($buyerId < 1 || (int)($_SESSION['buyer_id'] ?? 0) !== $buyerId) {
        return 'unverified';
    }
    require_once __DIR__ . '/buyer_account.php';
    try {
        $scope = brvtalBuyerAccountCheckoutScope($db, $buyerId);
    } catch (DomainException) {
        return 'unverified';
    }
    // An old guest session must not become a full account if activation races
    // with this request after SessionStart validated the persisted epoch.
    if (($scope !== null && $scope !== $orderId)
        || ($scope === null && isset($_SESSION['buyer_checkout_new_order']))) {
        return 'unverified';
    }
    $q = $db->prepare('SELECT id,status FROM ticket_orders
        WHERE id=? AND event_id=? AND buyer_id=? LIMIT 1');
    $q->execute([$orderId,$eventId,$buyerId]);
    return match (brvtal_public_ticket_checkout_refreshed_status($db, $q->fetch(PDO::FETCH_ASSOC))) {
        'paid' => 'approved', 'failed' => 'failed', 'cancelled' => 'cancelled',
        'draft','pending' => 'pending', default => 'unverified',
    };
}

/** #2120: the existing session is authority; a confirmation token is not account access. */
function brvtal_public_ticket_snapshot_scope(PDO $db, bool $byToken): ?array
{
    require_once __DIR__ . '/buyer_auth.php';
    require_once __DIR__ . '/buyer_account.php';
    $buyerId = (int)($_SESSION['buyer_id'] ?? 0);
    if ($buyerId > 0) {
        try {
            $scope = brvtalBuyerAccountCheckoutScope($db, $buyerId);
        } catch (DomainException) {
            return null;
        }
        if ($scope === null && !isset($_SESSION['buyer_checkout_new_order'])) {
            return ["o.buyer_id=? AND b.status='active' AND b.email_verified_at IS NOT NULL", [$buyerId], $buyerId];
        }
        if ($byToken && $scope !== null) {
            return ["o.buyer_id=? AND o.id=? AND b.status='guest' AND b.email_verified_at IS NULL AND o.status='paid'",
                [$buyerId, $scope], $buyerId];
        }
        return null;
    }
    // Only an existing, unexpired server-issued checkout grant may scope a
    // guest's lookup. Never manufacture a grant from a token, email or intent.
    $grants = $_SESSION['buyer_checkout_orders'] ?? null;
    if (!$byToken || !is_array($grants) || count($grants) > 8) {
        return null;
    }
    $now = time();
    $clauses = [];
    $params = [];
    foreach ($grants as $id => $grant) {
        if (!ctype_digit((string)$id) || (int)$id < 1 || !is_array($grant)
            || !is_int($grant['buyer_id'] ?? null) || $grant['buyer_id'] < 1
            || !is_bool($grant['created_new'] ?? null) || !is_int($grant['issued_at'] ?? null)
            || $grant['issued_at'] > $now || $grant['issued_at'] < $now - BRVTAL_BUYER_CHECKOUT_GRANT_SECONDS) {
            continue;
        }
        $clauses[] = '(o.id=? AND o.buyer_id=?)';
        array_push($params, (int)$id, $grant['buyer_id']);
    }
    return $clauses ? ["b.status IN ('guest','active') AND (" . implode(' OR ', $clauses) . ')', $params, 0] : null;
}

/** Read a frozen reservation, never generate a payment payload or renew a hold. */
function brvtal_public_ticket_checkout_snapshot(PDO $db, int $eventId, array $input): array
{
    $unknown = ['state'=>'unverified', 'replayed'=>false, 'can_start_payment'=>false];
    $byToken = array_key_exists('order_token', $input);
    $key = $input['idempotency_key'] ?? null;
    if ($byToken) {
        if (count($input) !== 1 || !is_string($input['order_token'])
            || !preg_match('/^[a-f0-9]{32}$/D', $input['order_token'])) {
            throw new InvalidArgumentException('INVALID_CHECKOUT');
        }
    } else {
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9:_-]{16,128}$/D', $key)
            || !in_array($input['method'] ?? null, ['CARD','NEQUI','PSE'], true)) {
            throw new InvalidArgumentException('INVALID_CHECKOUT');
        }
        if (array_key_exists('lines', $input) && count($input) === 3) {
            $expected = brvtal_public_ticket_checkout_cart_lines($input['lines']);
        } elseif (count($input) === 4) {
            $expected = brvtal_public_ticket_checkout_cart_lines([
                ['ticket_type_id'=>$input['ticket_type_id'] ?? null, 'quantity'=>$input['quantity'] ?? null],
            ]);
        } else {
            throw new InvalidArgumentException('INVALID_CHECKOUT');
        }
    }
    $authority = brvtal_public_ticket_snapshot_scope($db, $byToken);
    if ($eventId < 1 || $authority === null) {
        return $unknown;
    }
    [$scopeSql, $scopeParams, $buyerId] = $authority;
    $identity = $byToken ? $input['order_token'] : hash('sha256', "t13|$buyerId|$eventId|$key");
    $identitySql = $byToken ? 'o.public_id=UNHEX(?)' : 'o.checkout_key_hash=?';
    // One consistent SELECT, independent of editorial catalog, saleability,
    // available capacity or current Wompi configuration. No locks or writes.
    $q = $db->prepare("SELECT o.id,o.buyer_id,o.status,o.currency,o.total_cop,o.expires_at_utc,
        LOWER(HEX(o.public_id)) AS order_token, UTC_TIMESTAMP(6) AS observed_at,
        i.ticket_type_id,i.quantity,i.unit_price_cop,i.subtotal_cop,i.currency AS item_currency,
        i.event_id AS item_event, i.ticket_name_snapshot,
        a.provider,a.provider_reference,a.idempotency_key_hash,a.gross_amount_cop,a.status AS payment_status,
        h.event_id AS hold_event,h.quantity AS hold_quantity,h.kind AS hold_kind,
        h.status AS hold_status,h.expires_at_utc AS hold_expires
        FROM ticket_orders o JOIN ticket_buyers b ON b.id=o.buyer_id
        JOIN ticket_order_items i ON i.order_id=o.id
        JOIN ticket_payment_attempts a ON a.order_id=o.id
        LEFT JOIN ticket_inventory_holds h ON h.order_id=o.id AND h.ticket_type_id=i.ticket_type_id
        WHERE o.event_id=? AND $identitySql AND ($scopeSql)
        AND (SELECT COUNT(*) FROM ticket_payment_attempts p WHERE p.order_id=o.id)=1
        ORDER BY i.ticket_type_id LIMIT 11");
    $q->execute([$eventId, $identity, ...$scopeParams]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows || count($rows)>10) {
        return $unknown;
    }
    $order = $rows[0];
    $orderId = (int)$order['id'];
    $total = (int)$order['total_cop'];
    if ($order['currency'] !== 'COP' || $total < 1 || $total > 10000000
        || $order['provider'] !== 'wompi' || (int)$order['gross_amount_cop'] !== $total
        || !preg_match('/^BW7-' . $orderId . '-(CARD|NEQUI|PSE)-[a-f0-9]{24}$/D',
            (string)$order['provider_reference'], $reference)
        || !preg_match('/^[a-f0-9]{64}$/D', (string)$order['idempotency_key_hash'])) {
        return $unknown;
    }
    $method = $reference[1];
    $lines = [];
    $quantities = [];
    $subtotal = 0;
    $expiry = $order['expires_at_utc'];
    $active = $expiry !== null && $expiry > $order['observed_at'];
    $expired = $expiry !== null && $expiry <= $order['observed_at'];
    foreach ($rows as $row) {
        $type = (int)$row['ticket_type_id'];
        $quantity = (int)$row['quantity'];
        $unit = (int)$row['unit_price_cop'];
        $lineTotal = (int)$row['subtotal_cop'];
        if ($type < 1 || isset($quantities[$type]) || $quantity < 1 || $quantity > 20
            || $unit < 1 || $unit > 10000000 || $unit * $quantity !== $lineTotal
            || $row['item_currency'] !== 'COP' || (int)$row['item_event'] !== $eventId) {
            return $unknown;
        }
        $quantities[$type] = $quantity;
        $subtotal += $lineTotal;
        $lines[] = ['ticket_type_id'=>$type, 'name'=>$row['ticket_name_snapshot'], 'quantity'=>$quantity,
            'unit_price_cop'=>$unit, 'subtotal_cop'=>$lineTotal];
        if ($row['hold_expires'] !== null) {
            $expiry = $expiry === null ? $row['hold_expires'] : min($expiry, $row['hold_expires']);
            $expired = $expired || $row['hold_expires'] <= $order['observed_at'];
        }
        $active = $active && $row['hold_status'] === 'active' && $row['hold_kind'] === 'paid'
            && (int)$row['hold_event'] === $eventId && (int)$row['hold_quantity'] === $quantity
            && $row['hold_expires'] !== null && $row['hold_expires'] > $order['observed_at'];
    }
    if (array_sum($quantities)>20 || $subtotal !== $total) {
        // Discounted orders keep their existing confirmation path; never infer
        // their net snapshot from the gross lines or re-quote a coupon.
        return $unknown;
    }
    if (!$byToken) {
        $attemptDigest = hash('sha256', "t07|$buyerId|$orderId|$key");
        if ($expected !== $quantities || $input['method'] !== $method
            || !hash_equals((string)$order['idempotency_key_hash'], $attemptDigest)) {
            return $unknown;
        }
        try {
            brvtalPromoRejectUncodedReplay($db, $orderId);
        } catch (DomainException) {
            return $unknown;
        }
    }
    $payment = (string)$order['payment_status'];
    $state = brvtal_public_ticket_snapshot_state((string)$order['status'], $payment, $active, $expired);
    // Persisted attempt state is not proof of a new provider outcome. Even a
    // reserved order never grants permission to launch the widget from here.
    return ['state'=>$state, 'replayed'=>!$byToken, 'can_start_payment'=>false, 'snapshot'=>[
        'order_token'=>$order['order_token'], 'lines'=>$lines, 'total_cop'=>$total, 'currency'=>'COP',
        'method'=>$method, 'expires_at_utc'=>$expiry, 'payment_state'=>$payment,
    ]];
}

function brvtal_public_ticket_snapshot_state(string $order, string $payment, bool $active, bool $expired): string
{
    return match (true) {
        $order === 'paid' && $payment === 'approved' => 'approved',
        $order === 'refunded' && $payment === 'refunded' => 'refunded',
        $order === 'failed' && $payment === 'declined' => 'failed',
        $order === 'cancelled' && in_array($payment, ['created','declined'], true) => 'cancelled',
        in_array($order, ['pending','expired'], true)
            && in_array($payment, ['created','pending'], true) && ($expired || $order === 'expired') => 'expired',
        $order === 'pending' && $payment === 'pending' => 'payment_pending',
        $order === 'pending' && $payment === 'created' && $active => 'reserved',
        default => 'unverified',
    };
}

/** Same-origin event URL is the endpoint; never accept amount/status from client. */
function brvtal_public_ticket_checkout_http(PDO $db, int $eventId): void
{
    $action = (string)($_SERVER['HTTP_X_BRVTAL_TICKET_CHECKOUT'] ?? '');
    if (!in_array($action,['prepare','status','snapshot'],true)) return;
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') {
        json_response(['ok'=>false,'error'=>'HTTPS_REQUIRED'],403);
    }
    if (($action === 'status' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET')
        || ($action === 'snapshot' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST')) {
        brvtalTicketStatusRequireBudget('checkout');
    }
    require_once __DIR__ . '/buyer_auth.php';
    try {
        brvtalBuyerSessionStart();
        // PHP's session cache limiter can replace the endpoint's Cache-Control.
        header('Cache-Control: private, no-store');
        $buyerId = (int)($_SESSION['buyer_id'] ?? 0);
        $csrfValid = brvtalBuyerCsrfValid($_SERVER['HTTP_X_CSRF_TOKEN']??null);
        // #1940: nothing below writes the session; releasing its lock means a slow
        // checkout can never block the buyer's other requests.
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if ($action === 'snapshot') {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
                || ($buyerId > 0 ? !$csrfValid : !brvtal_public_ticket_checkout_same_origin())) {
                json_response(['ok'=>false,'error'=>'CSRF_OR_METHOD'],403);
            }
            json_response(['ok'=>true]+brvtal_public_ticket_checkout_snapshot($db, $eventId, input_json()),200);
        }
        if ($action==='status') {
            if (($_SERVER['REQUEST_METHOD']??'')!=='GET') json_response(['ok'=>false,'error'=>'INVALID_REQUEST'],422);
            // #1943: a guest checks its order with the opaque order token, no session needed.
            $token = (string)($_GET['order_token'] ?? '');
            if ($token !== '') {
                json_response(['ok'=>true,'state'=>brvtal_public_ticket_checkout_state_by_token($db,$eventId,$token)],200);
            }
            if ($buyerId < 1) json_response(['ok'=>false,'error'=>'AUTH_REQUIRED'],401);
            if (!preg_match('/^[1-9][0-9]{0,17}$/D',(string)($_GET['order_id']??''))) {
                json_response(['ok'=>false,'error'=>'INVALID_REQUEST'],422);
            }
            $state = brvtal_public_ticket_checkout_state($db,$eventId,$buyerId,(int)$_GET['order_id']);
            json_response(['ok'=>true,'state'=>$state],200);
        }
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {
            json_response(['ok'=>false,'error'=>'CSRF_OR_METHOD'],403);
        }
        $body = input_json();
        $marketingOptIn = $buyerId > 0 && $csrfValid
            && ($body['marketing_opt_in'] ?? null) === true
            && brvtal_public_ticket_checkout_marketing_load()
            && brvtalMarketingCheckoutIntent($body, true);
        unset($body['marketing_opt_in'], $body['marketing_consent_version']);
        if ($buyerId < 1) {
            // #1943: checkout without an account; the buyer is identified by email.
            if (!array_key_exists('buyer', $body)) json_response(['ok'=>false,'error'=>'AUTH_REQUIRED'],401);
            if (!brvtal_public_ticket_checkout_same_origin()) json_response(['ok'=>false,'error'=>'CSRF_OR_METHOD'],403);
            $guest = brvtal_public_ticket_checkout_guest_input($body['buyer']);
            require_once __DIR__ . '/password_rate_limit.php';
            $limit = brvtal_password_rate_limit_failure('__buyer_guest_checkout_email__' . $guest['email'],
                __DIR__ . '/../storage/buyer_rate_limits', null, '__account__');
            if ($limit['limited']) json_response(['ok'=>false,'error'=>'RATE_LIMITED'],429);
            $buyerId = brvtal_public_ticket_checkout_guest_buyer($db, $guest);
        } elseif (!$csrfValid) {
            json_response(['ok'=>false,'error'=>'CSRF_OR_METHOD'],403);
        }
        unset($body['buyer']); // A signed-in buyer keeps their account; the field is ignored.
        // T26 remains dormant; do not collect URL attribution in real checkout.
        if (getenv('BRVTAL_INTEGRATION_TESTS') === '1') {
            $ref = brvtal_public_ticket_checkout_referral($body, $_GET, $_SERVER);
            if ($ref !== null) $body['ref'] = $ref;
        }
        $result = brvtal_public_ticket_checkout_prepare($db,$eventId,$buyerId,$body,$marketingOptIn);
        $result['order_token'] = brvtal_public_ticket_checkout_order_token($db, (int)$result['order_id']);
        // #1958: Wompi returns the buyer to this order's confirmation page (no login needed),
        // on the same HTTPS origin the operator pinned as the return URL.
        $pinned = parse_url((string)($result['checkout']['redirect_url'] ?? ''));
        if (is_array($pinned) && ($pinned['scheme'] ?? '') === 'https' && isset($pinned['host'])
            && preg_match('/^[a-f0-9]{32}$/D', $result['order_token'])) {
            $result['checkout']['redirect_url'] = 'https://' . $pinned['host'] . '/compra/' . $result['order_token'];
        }
        json_response(['ok'=>true]+$result,200);
    } catch (InvalidArgumentException $error) {
        brvtal_public_ticket_checkout_log($error, $action);
        $code = $error->getMessage();
        // Guest field errors are safe to name so the form can point at the field.
        json_response(['ok'=>false,'error'=>str_starts_with($code, 'GUEST_') ? $code : 'INVALID_REQUEST'],422);
    } catch (DomainException $error) {
        brvtal_public_ticket_checkout_log($error, $action);
        $reason = $error->getMessage();
        if ($error instanceof BrvtalCheckoutPurchaseLimit
            && in_array($error->reason, ['below_min','above_type_max','above_buyer_max'], true)) {
            json_response(['ok'=>false,'error'=>'PURCHASE_LIMIT','reason'=>$error->reason],409);
        }
        if (in_array($reason, ['CHECKOUT_RETRYABLE','CHECKOUT_EXPIRED'], true)) {
            json_response(['ok'=>false,'error'=>$reason],409);
        }
        json_response(['ok'=>false,'error'=>'CHECKOUT_UNAVAILABLE'],409);
    } catch (Throwable $error) {
        brvtal_public_ticket_checkout_log($error, $action);
        json_response(['ok'=>false,'error'=>'CHECKOUT_UNAVAILABLE'],503);
    }
}
