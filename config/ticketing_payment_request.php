<?php
declare(strict_types=1);

require_once __DIR__ . '/ticketing_pos.php';
require_once __DIR__ . '/public_ticket_checkout.php';
require_once __DIR__ . '/migrations.php';
require_once __DIR__ . '/migration_reconcile.php';

/**
 * #2135 build-ahead only. No public endpoint, provider, issuance, mail or
 * production permission. The approval argument is trusted fixture context,
 * never a request field. Durable capabilities remain synthetic-only (#2500).
 */
function brvtalPaymentRequestAuthorize(PDO $db, int $actor, bool $approved): void
{
    if (!$approved || $actor < 1 || !brvtalTicketAdminSyntheticMode($db)) {
        throw new DomainException('PAYMENT_REQUEST_FORBIDDEN');
    }
    $q = $db->prepare('SELECT staff_role FROM admins WHERE id=? AND is_active=1 FOR UPDATE');
    $q->execute([$actor]);
    if (!brvtalPosOwner((string)$q->fetchColumn())) {
        throw new DomainException('PAYMENT_REQUEST_FORBIDDEN');
    }
}

/** Canonical order snapshot, with audit provenance, not a payment receipt. */
function brvtalPaymentRequestCreate(PDO $db, int $actor, array $input, bool $approved = false): array
{
    if (count($input) !== 5 || array_diff(array_keys($input),
        ['buyer_id','event_id','ticket_type_id','quantity','idempotency_key'])) {
        throw new InvalidArgumentException('PAYMENT_REQUEST_INVALID');
    }
    foreach (['buyer_id','event_id','ticket_type_id','quantity'] as $field) {
        if (!is_int($input[$field] ?? null) || $input[$field] < 1) {
            throw new InvalidArgumentException('PAYMENT_REQUEST_INVALID');
        }
    }
    $intent = $input['idempotency_key'] ?? null;
    $quantity = $input['quantity'];
    if ($quantity > 20 || !is_string($intent) || !preg_match('/^[A-Za-z0-9:_-]{16,128}$/D', $intent)) {
        throw new InvalidArgumentException('PAYMENT_REQUEST_INVALID');
    }
    if ($db->inTransaction()) {
        throw new LogicException('PAYMENT_REQUEST_TRANSACTION_ACTIVE');
    }
    $eventId = $input['event_id'];
    $typeId = $input['ticket_type_id'];
    $buyerId = $input['buyer_id'];
    $key = hash('sha256', 'payment-request:v1:' . $actor . ':' . $intent);
    $digest = hash('sha256', json_encode([$buyerId,$eventId,$typeId,$quantity], JSON_THROW_ON_ERROR));
    $db->beginTransaction();
    try {
        // Staff identity before Event follows the manual POS lock order. All
        // stock, quote and order locks occur after the shared Event mutex.
        brvtalPaymentRequestAuthorize($db, $actor, $approved);
        $q = $db->prepare('SELECT * FROM events WHERE id=? FOR UPDATE');
        $q->execute([$eventId]);
        $event = $q->fetch(PDO::FETCH_ASSOC);
        if (!$event) {
            throw new DomainException('PAYMENT_REQUEST_UNAVAILABLE');
        }
        $q = $db->prepare('SELECT id,status,total_cop,expires_at_utc,buyer_id,event_id FROM ticket_orders WHERE checkout_key_hash=? FOR UPDATE');
        $q->execute([$key]);
        $prior = $q->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            $q = $db->prepare('SELECT 1 FROM ticket_order_notes WHERE order_id=? AND actor_admin_id=? AND note_text=?');
            $q->execute([(int)$prior['id'],$actor,'payment-request:v1|' . $digest]);
            if (!$q->fetchColumn() || (int)$prior['buyer_id'] !== $buyerId || (int)$prior['event_id'] !== $eventId) {
                throw new DomainException('PAYMENT_REQUEST_CONFLICT');
            }
            $q = $db->prepare('SELECT ticket_type_id,quantity FROM ticket_order_items WHERE order_id=? FOR UPDATE');
            $q->execute([(int)$prior['id']]);
            $items = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($items) !== 1 || (int)$items[0]['ticket_type_id'] !== $typeId
                || (int)$items[0]['quantity'] !== $quantity) {
                throw new DomainException('PAYMENT_REQUEST_CONFLICT');
            }
            $db->commit();
            return ['order_id'=>(int)$prior['id'],'status'=>$prior['status'],
                'amount_cop'=>(int)$prior['total_cop'],'expires_at_utc'=>$prior['expires_at_utc'],'replayed'=>true];
        }
        $q = $db->prepare("SELECT id FROM ticket_buyers WHERE id=? AND status IN ('guest','active') FOR UPDATE");
        $q->execute([$buyerId]);
        if (!$q->fetchColumn()) {
            throw new DomainException('PAYMENT_REQUEST_UNAVAILABLE');
        }
        $q = $db->prepare('SELECT * FROM event_ticket_types WHERE id=? AND event_id=? FOR UPDATE');
        $q->execute([$typeId,$eventId]);
        $type = $q->fetch(PDO::FETCH_ASSOC);
        if (!$type || !brvtal_ticket_inventory_saleable($event,$type)) {
            throw new DomainException('PAYMENT_REQUEST_UNAVAILABLE');
        }
        // Link completion is web checkout, not door or already-received money.
        brvtal_public_ticket_checkout_enforce_limits($db,$eventId,$buyerId,$event,[$typeId=>$type],[$typeId=>$quantity]);
        $quote = brvtalPosChannelQuote($db,$eventId,$typeId,$quantity,'web');
        $total = $quote['subtotal_cop'];
        $db->prepare("INSERT INTO ticket_orders
            (public_id,buyer_id,event_id,checkout_key_hash,status,currency,total_cop)
            VALUES (?,?,?,?,'pending','COP',?)")->execute([random_bytes(16),$buyerId,$eventId,$key,$total]);
        $orderId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO ticket_order_items
            (order_id,event_id,ticket_type_id,ticket_name_snapshot,quantity,unit_price_cop,subtotal_cop,currency)
            VALUES (?,?,?,?,?,?,?,'COP')")->execute([$orderId,$eventId,$typeId,$type['name'],
                $quantity,$quote['unit_price_cop'],$total]);
        brvtal_ticket_inventory_hold($db,$orderId,$typeId,$quantity,'paid');
        $q = $db->prepare('SELECT expires_at_utc FROM ticket_inventory_holds WHERE order_id=? AND ticket_type_id=? FOR UPDATE');
        $q->execute([$orderId,$typeId]);
        $expiry = (string)$q->fetchColumn();
        $db->prepare('UPDATE ticket_orders SET expires_at_utc=? WHERE id=?')->execute([$expiry,$orderId]);
        $db->prepare('INSERT INTO ticket_order_notes(order_id,actor_admin_id,note_text) VALUES (?,?,?)')
            ->execute([$orderId,$actor,'payment-request:v1|' . $digest]);
        $db->commit();
        return ['order_id'=>$orderId,'status'=>'pending','amount_cop'=>$total,'expires_at_utc'=>$expiry,'replayed'=>false];
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

/** Synthetic cancellation only: never release a hold with uncertain payment. */
function brvtalPaymentRequestCancel(PDO $db, int $actor, int $eventId, int $orderId, string $intent, bool $approved = false): void
{
    if (!preg_match('/^[A-Za-z0-9:_-]{16,128}$/D', $intent)) {
        throw new InvalidArgumentException('PAYMENT_REQUEST_INVALID');
    }
    $key = hash('sha256', 'payment-request:v1:' . $actor . ':' . $intent);
    if ($db->inTransaction()) {
        throw new LogicException('PAYMENT_REQUEST_TRANSACTION_ACTIVE');
    }
    $db->beginTransaction();
    try {
        brvtalPaymentRequestAuthorize($db,$actor,$approved);
        brvtalPosEventLock($db,$eventId);
        $q = $db->prepare("SELECT o.status FROM ticket_orders o
            WHERE o.id=? AND o.event_id=? AND o.checkout_key_hash=? AND EXISTS (SELECT 1 FROM ticket_order_notes n
                WHERE n.order_id=o.id AND n.actor_admin_id=? AND n.note_text LIKE 'payment-request:v1|%') FOR UPDATE");
        $q->execute([$orderId,$eventId,$key,$actor]);
        if ($q->fetchColumn() !== 'pending') {
            throw new DomainException('PAYMENT_REQUEST_UNAVAILABLE');
        }
        $q = $db->prepare("SELECT 1 FROM ticket_payment_attempts WHERE order_id=?
            AND status <> 'declined' LIMIT 1 FOR UPDATE");
        $q->execute([$orderId]);
        if ($q->fetchColumn()) {
            throw new DomainException('PAYMENT_RECONCILIATION_REQUIRED');
        }
        $q = $db->prepare('SELECT 1 FROM ticket_issue_outbox WHERE order_id=? LIMIT 1 FOR UPDATE');
        $q->execute([$orderId]);
        if ($q->fetchColumn()) {
            throw new DomainException('PAYMENT_RECONCILIATION_REQUIRED');
        }
        $db->prepare("UPDATE ticket_orders SET status='cancelled',updated_at_utc=UTC_TIMESTAMP(6) WHERE id=?")->execute([$orderId]);
        $db->prepare("UPDATE ticket_inventory_holds SET status='released'
            WHERE order_id=? AND status='active'")->execute([$orderId]);
        $db->prepare('INSERT INTO ticket_order_notes(order_id,actor_admin_id,note_text) VALUES (?,?,?)')
            ->execute([$orderId,$actor,'payment-request:cancelled']);
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

/** A matching durable capability proves scope, not authority to mutate a payment. */
function brvtalPaymentRequestCapabilityHash(string $token): string
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        throw new InvalidArgumentException('PAYMENT_CAPABILITY_INVALID');
    }
    return hash('sha256','brvtal:payment-request:v1:' . $token);
}

/** Require both the canonical receipt and actual schema, even in a fixture. */
function brvtalPaymentRequestCapabilityReady(PDO $db): bool
{
    if (!brvtalTicketAdminSyntheticMode($db)) {
        return false;
    }
    $name = 'migration_zz_ticketing_payment_request_01.sql';
    try {
        $records = brvtal_migration_records($db);
        $checksum = brvtal_migration_checksum(__DIR__ . '/../database/' . $name);
        return isset($records[$name]['checksum_sha256'])
            && hash_equals($checksum, (string)$records[$name]['checksum_sha256'])
            && brvtalMigrationSchemaProof($db, $name)['complete'] === true;
    } catch (Throwable) {
        return false;
    }
}

/** Shared lock order and original intent proof for internal issue/revoke. */
function brvtalPaymentRequestCapabilityWrite(
    PDO $db, int $actor, int $eventId, int $orderId, string $intent, bool $approved, callable $change
): mixed {
    if ($orderId < 1 || $eventId < 1 || !preg_match('/^[A-Za-z0-9:_-]{16,128}$/D', $intent)) {
        throw new InvalidArgumentException('PAYMENT_REQUEST_INVALID');
    }
    if ($db->inTransaction()) {
        throw new LogicException('PAYMENT_REQUEST_TRANSACTION_ACTIVE');
    }
    $db->beginTransaction();
    try {
        brvtalPaymentRequestAuthorize($db,$actor,$approved);
        if (!brvtalPaymentRequestCapabilityReady($db)) {
            throw new DomainException('PAYMENT_CAPABILITY_UNAVAILABLE');
        }
        brvtalPosEventLock($db,$eventId);
        $key = hash('sha256','payment-request:v1:' . $actor . ':' . $intent);
        $q = $db->prepare("SELECT o.status,o.expires_at_utc FROM ticket_orders o
            WHERE o.id=? AND o.event_id=? AND o.checkout_key_hash=?
              AND EXISTS (SELECT 1 FROM ticket_order_notes n WHERE n.order_id=o.id
                AND n.actor_admin_id=? AND n.note_text REGEXP '^payment-request:v1[|][a-f0-9]{64}$')
            FOR UPDATE");
        $q->execute([$orderId,$eventId,$key,$actor]);
        $order = $q->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            throw new DomainException('PAYMENT_REQUEST_UNAVAILABLE');
        }
        $result = $change($order);
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function brvtalPaymentRequestCapabilityIssue(
    PDO $db, int $actor, int $eventId, int $orderId, string $intent, bool $approved = false
): string {
    return brvtalPaymentRequestCapabilityWrite($db,$actor,$eventId,$orderId,$intent,$approved,
        static function (array $order) use ($db,$actor,$eventId,$orderId): string {
            $q = $db->prepare("SELECT expires_at_utc FROM ticket_inventory_holds
                WHERE order_id=? AND event_id=? AND kind='paid' AND status='active'
                ORDER BY expires_at_utc LIMIT 1 FOR UPDATE");
            $q->execute([$orderId,$eventId]);
            $hold = $q->fetchColumn();
            $now = (string)$db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            if ($order['status'] !== 'pending' || !is_string($hold)
                || !is_string($order['expires_at_utc'])
                || min($hold,$order['expires_at_utc']) <= $now) {
                throw new DomainException('PAYMENT_REQUEST_UNAVAILABLE');
            }
            $q = $db->prepare('SELECT 1 FROM ticket_payment_request_capabilities WHERE order_id=? AND purpose=? FOR UPDATE');
            $q->execute([$orderId,'pay_order']);
            if ($q->fetchColumn()) {
                throw new DomainException('PAYMENT_CAPABILITY_ALREADY_ISSUED');
            }
            $token = bin2hex(random_bytes(32));
            $db->prepare('INSERT INTO ticket_payment_request_capabilities
                (token_hash,order_id,purpose,expires_at_utc,actor_admin_id,created_at_utc)
                VALUES (?,?,?,?,?,?)')->execute([brvtalPaymentRequestCapabilityHash($token),
                    $orderId,'pay_order',min($hold,$order['expires_at_utc']),$actor,$now]);
            return $token;
        });
}

function brvtalPaymentRequestCapabilityRevoke(
    PDO $db, int $actor, int $eventId, int $orderId, string $intent, bool $approved = false
): void {
    brvtalPaymentRequestCapabilityWrite($db,$actor,$eventId,$orderId,$intent,$approved,
        static function (array $order) use ($db,$actor,$orderId): void {
            $db->prepare("UPDATE ticket_payment_request_capabilities SET revoked_at_utc=UTC_TIMESTAMP(6)
                WHERE order_id=? AND purpose='pay_order' AND actor_admin_id=? AND revoked_at_utc IS NULL")
                ->execute([$orderId,$actor]);
        });
}

function brvtalPaymentRequestCapabilityMatches(
    PDO $db, string $token, int $orderId, string $purpose, int $now
): bool {
    if ($orderId < 1 || $purpose !== 'pay_order' || !preg_match('/^[a-f0-9]{64}$/D', $token)
        || !brvtalPaymentRequestCapabilityReady($db)) {
        return false;
    }
    // Read-only eligibility; a future redemption must re-check under its mutex.
    $utc = gmdate('Y-m-d H:i:s', $now);
    try {
        $q = $db->prepare("SELECT 1 FROM ticket_payment_request_capabilities c
            JOIN ticket_orders o ON o.id=c.order_id
            JOIN ticket_inventory_holds h ON h.order_id=o.id AND h.event_id=o.event_id
            WHERE c.token_hash=? AND c.order_id=? AND c.purpose=? AND c.revoked_at_utc IS NULL
              AND c.expires_at_utc>? AND o.status='pending' AND h.kind='paid' AND h.status='active'
              AND o.expires_at_utc>? AND h.expires_at_utc>? LIMIT 1");
        $q->execute([brvtalPaymentRequestCapabilityHash($token),$orderId,$purpose,$utc,$utc,$utc]);
        return $q->fetchColumn() !== false;
    } catch (PDOException) {
        return false;
    }
}
