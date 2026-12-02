<?php
declare(strict_types=1);

require_once __DIR__ . '/ticketing_pos.php';
require_once __DIR__ . '/public_ticket_checkout.php';

/**
 * #2135 build-ahead only. No public endpoint, provider, issuance, mail or
 * production permission. The approval argument is trusted fixture context,
 * never a request field. A later leaf must define durable capability storage.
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

/**
 * Fixture model of a future storage row. No token is generated, no URL
 * is returned, no production table or writer exists. A matching record only
 * proves scope, never authorizes a payment mutation or establishes a session.
 */
function brvtalPaymentRequestCapabilityHash(string $token): string
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) {
        throw new InvalidArgumentException('PAYMENT_CAPABILITY_INVALID');
    }
    return hash('sha256','brvtal:payment-request:v1:' . $token);
}

function brvtalPaymentRequestCapabilityMatches(
    PDO $db, array $record, string $token, int $orderId, string $purpose, int $now
): bool {
    if (!brvtalTicketAdminSyntheticMode($db)) {
        return false;
    }
    $matches = $orderId > 0 && ($record['order_id'] ?? null) === $orderId
        && $purpose === 'pay_order' && ($record['purpose'] ?? null) === $purpose
        && array_key_exists('revoked_at', $record) && $record['revoked_at'] === null
        && is_int($record['expires_at'] ?? null) && $record['expires_at'] > $now
        && preg_match('/^[a-f0-9]{64}$/D', $token) === 1
        && is_string($record['token_hash'] ?? null)
        && hash_equals($record['token_hash'],brvtalPaymentRequestCapabilityHash($token));
    if (!$matches) {
        return false;
    }
    // Read-only proof of current eligibility, not authority for a future write.
    // A redemption endpoint must re-check these facts under its own mutex.
    $q = $db->prepare("SELECT 1 FROM ticket_orders o JOIN ticket_inventory_holds h
        ON h.order_id=o.id AND h.event_id=o.event_id
        WHERE o.id=? AND o.status='pending' AND h.kind='paid' AND h.status='active'
          AND o.expires_at_utc>? AND h.expires_at_utc>? LIMIT 1");
    $utc = gmdate('Y-m-d H:i:s', $now);
    $q->execute([$orderId,$utc,$utc]);
    return $q->fetchColumn() !== false;
}
