<?php
declare(strict_types=1);

require_once __DIR__ . '/ticketing_inventory.php';
require_once __DIR__ . '/ticketing_mail_outbox.php';

/** T28 is opt-in and pre-live by default; no unapproved PII or provider writes. */
function brvtal_waitlist_enabled(): bool
{
    return getenv('BRVTAL_WAITLIST_TESTING') === '1'
        || (getenv('BRVTAL_WAITLIST_ENABLED') === '1'
            && getenv('BRVTAL_TICKET_MAIL_PRIVACY_APPROVED') === '1');
}

/**
 * Invitations cannot be activated merely by enabling signups. Until an
 * independently verified checkout-token redemption flow is deployed, offers
 * stay blocked. No self-attestation here replaces D-063 / release approval.
 */
function brvtal_waitlist_offers_enabled(): bool
{
    if (getenv('BRVTAL_WAITLIST_TESTING') === '1') {
        return true;
    }
    return brvtal_waitlist_enabled()
        && getenv('BRVTAL_WAITLIST_OFFERS_ENABLED') === '1'
        && getenv('BRVTAL_WAITLIST_REDEMPTION_VERIFIED') === '1';
}

/**
 * Testing flags must never turn a production database into a synthetic fixture.
 * Actual production operations remain protected by the independent privacy
 * and offer gates; tests may mutate only disposable brvtal_test* databases.
 */
function brvtal_waitlist_assert_test_storage(PDO $db): void
{
    if (getenv('BRVTAL_WAITLIST_TESTING') !== '1') return;
    if (getenv('BRVTAL_INTEGRATION_TESTS') !== '1') {
        throw new DomainException('WAITLIST_TEST_DATABASE_REQUIRED');
    }
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($database)
        || preg_match('/^brvtal_test[A-Za-z0-9_]*$/D', $database) !== 1) {
        throw new DomainException('WAITLIST_TEST_DATABASE_REQUIRED');
    }
}

function brvtal_waitlist_clock(?DateTimeImmutable $now = null): DateTimeImmutable
{
    return ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'));
}

function brvtal_waitlist_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

/**
 * Read-only public chooser. A ticket type appears only when its event/type
 * inventory is exhausted; POST still revalidates identity, consent and state.
 * Missing schema or disabled privacy gate means no subscription form.
 */
/**
 * A published Event cannot leak to anonymous visitors or accept interest
 * before its explicitly scheduled Bogota publication time.
 */
function brvtal_waitlist_publication_open(array $event, DateTimeImmutable $now): bool
{
    $raw = trim((string)($event['published_at'] ?? ''));
    if ($raw === '') return false;
    try {
        $published = new DateTimeImmutable($raw,new DateTimeZone('America/Bogota'));
        return $published <= $now->setTimezone(new DateTimeZone('America/Bogota'));
    } catch (Throwable) {
        return false;
    }
}

function brvtal_waitlist_public_types(PDO $db, int $eventId): array
{
    if ($eventId < 1 || !brvtal_waitlist_enabled()) return [];
    try {
        $q = $db->prepare('SELECT e.status,e.event_date,e.published_at,i.capacity FROM events e
            JOIN ticket_inventory_events i ON i.event_id=e.id WHERE e.id=?');
        $q->execute([$eventId]);
        $event = $q->fetch(PDO::FETCH_ASSOC);
        $clock = brvtal_waitlist_clock();
        if (!$event || !in_array((string)$event['status'],
            ['published','sold_out','tickets_available','last_tickets'],true)
            || !brvtal_waitlist_publication_open($event,$clock)
            || (string)$event['event_date'] <= $clock->setTimezone(
                new DateTimeZone('America/Bogota'))->format('Y-m-d H:i:s')) {
            return [];
        }
        $q = $db->prepare("SELECT t.id,t.name,i.capacity FROM event_ticket_types t
            JOIN ticket_inventory_types i ON i.ticket_type_id=t.id
            WHERE t.event_id=? AND t.status='active' AND t.currency='COP'
            ORDER BY t.sort_order,t.id LIMIT 30");
        $q->execute([$eventId]);
        $utc = $clock->format('Y-m-d H:i:s.u');
        $eventLeft = (int)$event['capacity'] -
            array_sum(brvtal_ticket_inventory_usage($db,$eventId,0,$utc));
        $types = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $type) {
            $typeLeft = (int)$type['capacity'] -
                array_sum(brvtal_ticket_inventory_usage($db,$eventId,(int)$type['id'],$utc));
            if ($eventLeft > 0 && $typeLeft > 0) continue;
            $types[] = ['id'=>(int)$type['id'],'name'=>(string)$type['name']];
        }
        return $types;
    } catch (Throwable) {
        return []; // Fail closed if inventory/migration not yet present.
    }
}

function brvtal_waitlist_subscribe(
    PDO $db, int $eventId, int $typeId, int $buyerId, string $consent,
    string $honeypot = '', ?DateTimeImmutable $now = null
): string {
    if (!brvtal_waitlist_enabled()) throw new DomainException('WAITLIST_DISABLED');
    if ($eventId < 1 || $typeId < 1 || $buyerId < 1 || $honeypot !== ''
        || $consent !== 'waitlist-v1') throw new InvalidArgumentException('WAITLIST_INVALID');
    if ($db->inTransaction()) throw new LogicException('WAITLIST_TRANSACTION_OWNED');
    brvtal_waitlist_assert_test_storage($db);
    $db->beginTransaction();
    try {
        // Same Event mutex as checkout T05. Never join cancelled, past or draft nights.
        $q = $db->prepare('SELECT status,event_date,published_at FROM events WHERE id=? FOR UPDATE');
        $q->execute([$eventId]);
        $event = $q->fetch(PDO::FETCH_ASSOC);
        $clock = brvtal_waitlist_clock($now);
        if (!$event || !in_array($event['status'],
            ['published','sold_out','tickets_available','last_tickets'], true)
            || !brvtal_waitlist_publication_open($event,$clock)
            || (string)$event['event_date'] <= $clock->setTimezone(
                new DateTimeZone('America/Bogota'))->format('Y-m-d H:i:s')) {
            throw new DomainException('WAITLIST_EVENT_CLOSED');
        }
        $q = $db->prepare("SELECT id FROM event_ticket_types
            WHERE id=? AND event_id=? AND status='active' AND currency='COP'");
        $q->execute([$typeId,$eventId]);
        if (!$q->fetchColumn()) throw new DomainException('WAITLIST_TYPE_CLOSED');
        $q = $db->prepare('SELECT email,email_verified_at,status FROM ticket_buyers
            WHERE id=? FOR UPDATE');
        $q->execute([$buyerId]);
        $buyer = $q->fetch(PDO::FETCH_ASSOC);
        if (!$buyer || $buyer['status'] !== 'active'
            || !$buyer['email_verified_at']
            || !filter_var($buyer['email'], FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('WAITLIST_VERIFIED_BUYER_REQUIRED');
        }
        $q = $db->prepare('SELECT id,status FROM ticket_waitlist_entries
            WHERE event_id=? AND ticket_type_id=? AND buyer_id=? FOR UPDATE');
        $q->execute([$eventId,$typeId,$buyerId]);
        $existing = $q->fetch(PDO::FETCH_ASSOC);
        if ($existing && $existing['status'] !== 'unsubscribed') {
            $db->commit();
            return 'already_registered'; // No repeat email / double enrollment.
        }
        $q = $db->prepare('SELECT COUNT(*) FROM ticket_waitlist_entries
            WHERE buyer_id=? AND created_at_utc>DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 1 DAY)');
        $q->execute([$buyerId]);
        if (!$existing && (int)$q->fetchColumn() >= 5) {
            throw new DomainException('WAITLIST_RATE_LIMIT');
        }
        $token = brvtal_waitlist_token();
        $digest = hash('sha256', $token);
        if ($existing) {
            $id = (int)$existing['id'];
            $q = $db->prepare("UPDATE ticket_waitlist_entries SET
                status='waiting',unsubscribe_hash=?,offer_hash=NULL,
                offer_expires_at_utc=NULL,consent_version=?,consent_at_utc=?
                WHERE id=?");
            $q->execute([$digest,$consent,$clock->format('Y-m-d H:i:s.u'),$id]);
        } else {
            $q = $db->prepare('INSERT INTO ticket_waitlist_entries
                (event_id,ticket_type_id,buyer_id,consent_version,consent_at_utc,unsubscribe_hash)
                VALUES (?,?,?,?,?,?)');
            $q->execute([$eventId,$typeId,$buyerId,$consent,
                $clock->format('Y-m-d H:i:s.u'),$digest]);
            $id = (int)$db->lastInsertId();
        }
        $unsubscribeUrl = "https://www.brvtal.com.co/api/ticketing/waitlist.php?token=".$token;
        brvtal_ticket_waitlist_mail_enqueue($db,$id,'join',(string)$buyer['email'],
            'Lista de espera BRVTAL',
            "Confirmamos tu inscripción consentida. No es una compra ni reserva. ".
            "Para cancelar la inscripción y cualquier invitación, confirma tu baja en ".
            $unsubscribeUrl, $unsubscribeUrl);
        $db->commit();
        return 'waiting'; // No order, provider charge, hold or issued ticket.
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * Last local authorization point for a sealed waitlist message. The caller
 * owns the transaction and fences its outbox lease after locking the event.
 */
function brvtal_waitlist_dispatch_reason(PDO $db, array $job, array $plain): ?string
{
    $offer = $job['template_key'] === 'waitlist_offer';
    if ($offer ? !brvtal_waitlist_offers_enabled() : !brvtal_waitlist_enabled()) {
        return 'waitlist_disabled';
    }
    brvtal_waitlist_assert_test_storage($db);
    $id = (int)substr((string)$job['related_ref'], strlen('waitlist:'));
    $q = $db->prepare('SELECT event_id FROM ticket_waitlist_entries WHERE id=?');
    $q->execute([$id]);
    $eventId = (int)$q->fetchColumn();
    if ($eventId < 1) return 'waitlist_ineligible';
    $q = $db->prepare('SELECT status,event_date,published_at FROM events WHERE id=? FOR UPDATE');
    $q->execute([$eventId]);
    $event = $q->fetch(PDO::FETCH_ASSOC);
    $q = $db->prepare('SELECT * FROM ticket_waitlist_entries WHERE id=? AND event_id=? FOR UPDATE');
    $q->execute([$id,$eventId]);
    $entry = $q->fetch(PDO::FETCH_ASSOC);
    if (!$entry || $entry['status'] === 'unsubscribed' || $entry['consent_version'] !== 'waitlist-v1') {
        return 'consent_revoked';
    }
    if (!in_array($entry['status'], ['waiting','offered'], true)
        || ($offer && $entry['status'] !== 'offered')) return 'waitlist_ineligible';
    $q = $db->prepare('SELECT email,status,email_verified_at FROM ticket_buyers WHERE id=? FOR UPDATE');
    $q->execute([(int)$entry['buyer_id']]);
    $buyer = $q->fetch(PDO::FETCH_ASSOC);
    if (!$buyer || $buyer['status'] !== 'active' || !$buyer['email_verified_at']
        || !filter_var($buyer['email'], FILTER_VALIDATE_EMAIL)
        || !hash_equals((string)$buyer['email'], (string)$job['recipient_email'])) {
        return 'waitlist_buyer_ineligible';
    }
    $q = $db->prepare('SELECT status,currency,available_from,available_until FROM event_ticket_types
        WHERE id=? AND event_id=? FOR UPDATE');
    $q->execute([(int)$entry['ticket_type_id'],$eventId]);
    $type = $q->fetch(PDO::FETCH_ASSOC);
    $clock = new DateTimeImmutable((string)$db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(),
        new DateTimeZone('UTC'));
    if (!$event || !$type || $type['status'] !== 'active' || $type['currency'] !== 'COP'
        || !in_array($event['status'], ['published','sold_out','tickets_available','last_tickets'], true)
        || !brvtal_waitlist_publication_open($event,$clock)
        || (string)$event['event_date'] <= $clock->setTimezone(
            new DateTimeZone('America/Bogota'))->format('Y-m-d H:i:s')
        || ($offer && !brvtal_ticket_inventory_saleable($event,$type,$clock))) {
        return 'waitlist_event_closed';
    }
    if (!$offer) {
        return preg_match('~https://www\.brvtal\.com\.co/api/ticketing/waitlist\.php\?token=([A-Za-z0-9_-]{43})$~D',
            $plain['body_text'], $match) && hash_equals((string)$entry['unsubscribe_hash'],hash('sha256',$match[1]))
            ? null : 'waitlist_token_stale';
    }
    if ((string)$entry['offer_expires_at_utc'] <= $clock->format('Y-m-d H:i:s.u')) {
        return 'waitlist_expired';
    }
    return preg_match('/^Hay una invitación limitada hasta ([0-9-]+ [0-9:.]+) UTC\. Código: ([A-Za-z0-9_-]{43})\./u',
        $plain['body_text'], $match)
        && hash_equals((string)$entry['offer_expires_at_utc'],$match[1])
        && hash_equals((string)$entry['offer_hash'],hash('sha256',$match[2]))
        ? null : 'waitlist_token_stale';
}

/** Hashed secret grants only unsubscribe, not login, purchase or an inventory hold. */
function brvtal_waitlist_unsubscribe(PDO $db, string $token): bool
{
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)) {
        throw new InvalidArgumentException('WAITLIST_INVALID_TOKEN');
    }
    if ($db->inTransaction()) throw new LogicException('WAITLIST_TRANSACTION_OWNED');
    brvtal_waitlist_assert_test_storage($db);
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT id,status FROM ticket_waitlist_entries
            WHERE unsubscribe_hash=? FOR UPDATE');
        $q->execute([hash('sha256', $token)]);
        $entry = $q->fetch(PDO::FETCH_ASSOC);
        if (!$entry || in_array($entry['status'], ['unsubscribed','redeemed'], true)) {
            $db->commit();
            return false;
        }
        $id = (int)$entry['id'];
        $q = $db->prepare("UPDATE ticket_waitlist_entries
            SET status='unsubscribed',offer_hash=NULL,offer_expires_at_utc=NULL
            WHERE id=? AND status<>'unsubscribed'");
        $q->execute([$id]);
        if ($q->rowCount() !== 1) throw new DomainException('WAITLIST_UNSUBSCRIBE_CONFLICT');
        // Do not overwrite a sending lease: the worker might already have
        // crossed the local dispatch boundary. Revoked consent is visible to
        // its pre-dispatch fence; a later provider receipt remains authoritative.
        $historyReady = (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ticket_mail_history'")->fetchColumn() === 1;
        $proof = 'attempts=0';
        if ($historyReady) {
            $proof .= " AND NOT EXISTS (SELECT 1 FROM ticket_mail_history h
                WHERE h.outbox_id=ticket_mail_outbox.id
                AND (h.resend_email_id IS NOT NULL OR h.delivery_state<>'queued'))";
        }
        $cancel = $db->prepare("UPDATE ticket_mail_outbox
            SET state=IF($proof,'suppressed','uncertain'),
                last_error_code=IF($proof,'consent_revoked','receipt_unknown'),
                locked_until=NULL,updated_at=UTC_TIMESTAMP()
            WHERE related_ref=? AND state IN ('queued','retry')
            AND provider_message_id IS NULL AND accepted_at IS NULL");
        $cancel->execute(['waitlist:'.$id]);
        if ($historyReady) {
            $audit = $db->prepare("UPDATE ticket_mail_history h JOIN ticket_mail_outbox o ON o.id=h.outbox_id
                SET h.delivery_state='suppressed',h.state_at=UTC_TIMESTAMP()
                WHERE o.related_ref=? AND o.state='suppressed'
                AND h.delivery_state='queued' AND h.resend_email_id IS NULL");
            $audit->execute(['waitlist:'.$id]);
        }
        $db->commit();
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * Convert exactly one still-valid invitation into a paid checkout hold.
 * The caller owns the SAME checkout transaction and must roll it back on ANY
 * exception. No payment, ticket, message or commit happens in this helper.
 * The event mutex serializes competing checkout and admin offers across types.
 * The checkout entrypoint may call this only after its T22 claims are released.
 */
function brvtal_waitlist_redeem_into_hold(
    PDO $db, string $token, int $orderId, int $buyerId, int $typeId,
    ?DateTimeImmutable $now = null
): array {
    if (!brvtal_waitlist_offers_enabled()) {
        throw new DomainException('WAITLIST_OFFERS_DISABLED');
    }
    if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $token)
        || $orderId < 1 || $buyerId < 1 || $typeId < 1) {
        throw new InvalidArgumentException('WAITLIST_REDEMPTION_INVALID');
    }
    if (!$db->inTransaction()) {
        throw new LogicException('WAITLIST_CHECKOUT_TRANSACTION_REQUIRED');
    }
    brvtal_waitlist_assert_test_storage($db);

    // Match inventory_hold's lock order: first resolve the immutable mapping,
    // then lock the event BEFORE reading any mutable order or offer rows.
    $lookup = $db->prepare('SELECT event_id FROM ticket_orders WHERE id=?');
    $lookup->execute([$orderId]);
    $eventId = (int)$lookup->fetchColumn();
    if ($eventId < 1) throw new DomainException('WAITLIST_ORDER_NOT_ELIGIBLE');

    $lock = $db->prepare('SELECT id FROM events WHERE id=? FOR UPDATE');
    $lock->execute([$eventId]);
    if (!$lock->fetchColumn()) throw new DomainException('WAITLIST_EVENT_CLOSED');
    $order = $db->prepare('SELECT buyer_id,status FROM ticket_orders
        WHERE id=? AND event_id=? FOR UPDATE');
    $order->execute([$orderId, $eventId]);
    $current = $order->fetch(PDO::FETCH_ASSOC);
    if (!$current || (int)$current['buyer_id'] !== $buyerId
        || !in_array($current['status'], ['draft','pending'], true)) {
        throw new DomainException('WAITLIST_ORDER_NOT_ELIGIBLE');
    }

    $entry = $db->prepare("SELECT id,buyer_id,event_id,ticket_type_id,offer_expires_at_utc
        FROM ticket_waitlist_entries WHERE offer_hash=? AND status='offered' FOR UPDATE");
    $entry->execute([hash('sha256', $token)]);
    $offer = $entry->fetch(PDO::FETCH_ASSOC);
    $clock = brvtal_waitlist_clock($now);
    if (!$offer || (int)$offer['buyer_id'] !== $buyerId
        || (int)$offer['event_id'] !== $eventId
        || (int)$offer['ticket_type_id'] !== $typeId
        || (string)$offer['offer_expires_at_utc'] <= $clock->format('Y-m-d H:i:s.u')) {
        throw new DomainException('WAITLIST_OFFER_NOT_ELIGIBLE');
    }

    $buyer = $db->prepare('SELECT status,email_verified_at FROM ticket_buyers
        WHERE id=? FOR UPDATE');
    $buyer->execute([$buyerId]);
    $verified = $buyer->fetch(PDO::FETCH_ASSOC);
    if (!$verified || $verified['status'] !== 'active' || !$verified['email_verified_at']) {
        throw new DomainException('WAITLIST_VERIFIED_BUYER_REQUIRED');
    }

    // Release ONLY this offer's counted unit, then claim it in T05 within
    // the caller-owned transaction. An unsuccessful hold MUST roll back both.
    $mark = $db->prepare("UPDATE ticket_waitlist_entries
        SET status='redeemed',offer_hash=NULL,offer_expires_at_utc=NULL
        WHERE id=? AND status='offered'");
    $mark->execute([(int)$offer['id']]);
    if ($mark->rowCount() !== 1) throw new DomainException('WAITLIST_OFFER_COLLISION');
    return brvtal_ticket_inventory_hold($db, $orderId, $typeId, 1, 'paid', 600, $clock);
}

/**
 * Read-only rotation plan for one queue, under the caller's Event transaction.
 * Waiting order is effective priority then immutable id; expired eligible
 * offers receive proposed tail priorities in that same order. The caller
 * must retain the mutex through any future transition; this helper never
 * changes an entry, records an attempt, reserves capacity or sends a message.
 *
 * @return array{waiting_entry_ids: list<int>, return_priorities: list<array{entry_id:int,priority_at_utc:string}>}
 */
function brvtal_waitlist_rotation_read(
    PDO $db,
    int $eventId,
    int $typeId,
    ?DateTimeImmutable $now = null
): array {
    if (!brvtal_waitlist_offers_enabled()) {
        throw new DomainException('WAITLIST_OFFERS_DISABLED');
    }
    if ($eventId < 1 || $typeId < 1) {
        throw new InvalidArgumentException('WAITLIST_INVALID_OFFER');
    }
    if (!$db->inTransaction()) {
        throw new LogicException('WAITLIST_ROTATION_TRANSACTION_REQUIRED');
    }
    brvtal_waitlist_assert_test_storage($db);

    // Same Event-first mutex as T05 and offer/redeem; do not use a stale
    // consistent snapshot if the caller started its transaction earlier.
    $lock = $db->prepare('SELECT id FROM events WHERE id=? FOR UPDATE');
    $lock->execute([$eventId]);
    if (!$lock->fetchColumn()) {
        throw new DomainException('WAITLIST_EVENT_CLOSED');
    }
    $lock = $db->prepare('SELECT id FROM event_ticket_types WHERE id=? AND event_id=? FOR UPDATE');
    $lock->execute([$typeId, $eventId]);
    if (!$lock->fetchColumn()) {
        throw new DomainException('WAITLIST_TYPE_CLOSED');
    }

    // Both additive tables must exist before a future rotation can be planned.
    // Probe the attempt schema without reading or writing any attempt data.
    $db->query('SELECT entry_id,attempt_no FROM ticket_waitlist_offer_attempts LIMIT 0');
    $q = $db->prepare("SELECT w.id,w.status,w.offer_expires_at_utc,
        COALESCE(p.priority_at_utc,w.created_at_utc) AS effective_at_utc,
        (w.consent_version='waitlist-v1' AND b.status='active'
            AND b.email_verified_at IS NOT NULL) AS eligible
        FROM ticket_waitlist_entries w
        LEFT JOIN ticket_waitlist_return_priorities p ON p.entry_id=w.id
        JOIN ticket_buyers b ON b.id=w.buyer_id
        WHERE w.event_id=? AND w.ticket_type_id=? AND w.status IN ('waiting','offered')
        ORDER BY effective_at_utc,w.id FOR UPDATE");
    $q->execute([$eventId, $typeId]);
    $clock = brvtal_waitlist_clock($now);
    $utc = $clock->format('Y-m-d H:i:s.u');
    $waiting = [];
    $expired = [];
    $max = null;
    while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
        // The last active entry is the maximum even if currently ineligible.
        $max = (string)$row['effective_at_utc'];
        if (!(bool)$row['eligible']) {
            continue;
        }
        if ($row['status'] === 'waiting') {
            $waiting[] = (int)$row['id'];
        } elseif ((string)$row['offer_expires_at_utc'] <= $utc) {
            $expired[] = (int)$row['id'];
        }
    }
    $q->closeCursor();
    $returns = [];
    if ($expired && $max !== null) {
        $tail = $clock;
        if ($max >= $utc) {
            $tail = new DateTimeImmutable($max, new DateTimeZone('UTC'));
            $tail = $tail->modify('+1 microsecond');
        }
        foreach ($expired as $id) {
            $priority = $tail->format('Y-m-d H:i:s.u');
            if (strlen($priority) !== 26 || $priority < $utc || $priority <= $max) {
                throw new DomainException('WAITLIST_ROTATION_PRIORITY_OVERFLOW');
            }
            $returns[] = ['entry_id' => $id, 'priority_at_utc' => $priority];
            $tail = $tail->modify('+1 microsecond');
        }
    }
    return ['waiting_entry_ids' => $waiting, 'return_priorities' => $returns];
}

/** One private invitation at a time, serialized by T05 Event row lock. */
function brvtal_waitlist_offer(PDO $db, int $eventId, int $typeId, ?DateTimeImmutable $now = null): ?array
{
    if (!brvtal_waitlist_offers_enabled()) throw new DomainException('WAITLIST_OFFERS_DISABLED');
    if ($eventId < 1 || $typeId < 1 || $db->inTransaction()) {
        throw new InvalidArgumentException('WAITLIST_INVALID_OFFER');
    }
    brvtal_waitlist_assert_test_storage($db);
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT e.id,e.status,e.event_date,e.published_at,
            i.capacity AS event_capacity FROM events e
            JOIN ticket_inventory_events i ON i.event_id=e.id WHERE e.id=? FOR UPDATE');
        $q->execute([$eventId]); $event=$q->fetch(PDO::FETCH_ASSOC);
        $q=$db->prepare('SELECT t.id,t.status,t.currency,t.available_from,t.available_until,
            i.capacity FROM event_ticket_types t
            JOIN ticket_inventory_types i ON i.ticket_type_id=t.id
            WHERE t.id=? AND t.event_id=? FOR UPDATE');
        $q->execute([$typeId,$eventId]); $type=$q->fetch(PDO::FETCH_ASSOC);
        $clock=brvtal_waitlist_clock($now);
        if (!$event || !$type || !brvtal_ticket_inventory_saleable($event,$type,$clock)) {
            throw new DomainException('WAITLIST_EVENT_CLOSED');
        }
        $utc=$clock->format('Y-m-d H:i:s.u');
        $q=$db->prepare("UPDATE ticket_waitlist_entries SET status='waiting',
            offer_hash=NULL,offer_expires_at_utc=NULL WHERE event_id=?
            AND status='offered' AND offer_expires_at_utc<=?");
        $q->execute([$eventId,$utc]);
        $eventUsage=brvtal_ticket_inventory_usage($db,$eventId,0,$utc);
        $typeUsage=brvtal_ticket_inventory_usage($db,$eventId,$typeId,$utc);
        if (array_sum($eventUsage)>=(int)$event['event_capacity']
            || array_sum($typeUsage)>=(int)$type['capacity']) {
            $db->commit();
            return null;
        }
        $q=$db->prepare("SELECT w.id,b.email FROM ticket_waitlist_entries w
            JOIN ticket_buyers b ON b.id=w.buyer_id
            WHERE w.event_id=? AND w.ticket_type_id=? AND w.status='waiting'
            AND b.status='active' AND b.email_verified_at IS NOT NULL
            ORDER BY w.created_at_utc,w.id LIMIT 1 FOR UPDATE");
        $q->execute([$eventId,$typeId]); $entry=$q->fetch(PDO::FETCH_ASSOC);
        if (!$entry) { $db->commit(); return null; }
        $token=brvtal_waitlist_token();
        $expiry=$clock->modify('+10 minutes')->format('Y-m-d H:i:s.u');
        $q=$db->prepare("UPDATE ticket_waitlist_entries
            SET status='offered',offer_hash=?,offer_expires_at_utc=?
            WHERE id=? AND status='waiting'");
        $q->execute([hash('sha256',$token),$expiry,(int)$entry['id']]);
        if ($q->rowCount()!==1) throw new DomainException('WAITLIST_OFFER_COLLISION');
        brvtal_ticket_waitlist_mail_enqueue($db,(int)$entry['id'],'offer',
            (string)$entry['email'],'Cupo liberado en BRVTAL',
            "Hay una invitación limitada hasta ".$expiry." UTC. Código: ".$token.
            ". No es una compra, un pago ni una boleta. El checkout requiere validación independiente.");
        $db->commit();
        return ['entry_id'=>(int)$entry['id'],'expires_at_utc'=>$expiry];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
