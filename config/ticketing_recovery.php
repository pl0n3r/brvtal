<?php
declare(strict_types=1);
require_once __DIR__ . '/ticketing_staff_permissions.php';
require_once __DIR__ . '/ticketing_mail_mode.php';
require_once __DIR__ . '/ticketing_recovery_consent.php';

/** Share one verified, read-only staff-role lookup across view and JSON controller. */
function brvtalRecoveryAdminIdentity(PDO $db): array
{
    $actor = (int)($_SESSION['admin_id'] ?? 0);
    if ($actor < 1) {
        return [0, ''];
    }
    $lookup = $db->prepare(
        'SELECT staff_role FROM admins WHERE id=? AND is_active=1 LIMIT 1'
    );
    $lookup->execute([$actor]);
    return [$actor, (string)($lookup->fetchColumn() ?: '')];
}

/** T29: explicit marketing opt-in, separate from terms/transactional mail. */
function brvtalRecoverySynthetic(PDO $db): bool {
    return BrvtalRecoveryConsentFixture::allowed($db);
}
function brvtalRecoveryInput(array $value): array {
    if (array_diff(array_keys($value), ['order_id','campaign','idempotency_key'])
        || !is_int($value['order_id'] ?? null) || $value['order_id'] < 1
        || !is_string($value['campaign'] ?? null)
        || !preg_match('/^[a-z0-9_-]{1,32}$/D', $value['campaign'])
        || !is_string($value['idempotency_key'] ?? null)
        || !preg_match('/^[A-Za-z0-9_-]{20,64}$/D', $value['idempotency_key'])) {
        throw new InvalidArgumentException('RECOVERY_INVALID_INPUT');
    }
    return $value;
}
function brvtalRecoveryTemplate(string $event, string $slug): array {
    $event = trim(preg_replace('/[\r\n\x00-\x1f]+/u', ' ', $event) ?? '');
    $event = mb_substr($event, 0, 120, 'UTF-8');
    $link = preg_match('/^[a-z0-9-]{1,100}$/D', $slug)
        ? 'https://www.brvtal.com.co/events/' . $slug
        : 'https://www.brvtal.com.co/';
    return ['subject'=>'¿Sigues interesado en ' . $event . '?',
        'text'=>'Mensaje publicitario de prueba, NO enviado. Puedes volver al evento y elegir de nuevo. '
          . 'Los cupos y precios deben verificarse de nuevo; no se recupera ninguna reserva, '
          . 'ni se procesa un pago. Puedes retirar tu consentimiento de marketing en cualquier momento.',
        'event_url'=>$link,'marketing'=>true,'sent'=>false,'restore_hold'=>false];
}
/** Only durable PREVIEWS. No provider, mail outbox, checkout or inventory writes. */
function brvtalRecoveryPlan(PDO $db, int $actor, string $role, array $input): array {
    $input = brvtalRecoveryInput($input);
    if ($actor < 1 || !brvtalTicketingCan($role, 'mail')
        || !brvtalTicketingCan($role, 'buyers')) throw new DomainException('FORBIDDEN');
    if (!brvtalRecoverySynthetic($db)) throw new DomainException('SYNTHETIC_ONLY');
    $db->beginTransaction();
    try {
        $db->exec('DELETE FROM ticket_recovery_previews WHERE retention_until_utc<=UTC_TIMESTAMP(6)');
        $row = brvtalRecoveryLockedOrder($db, $input['order_id']);
        $suppressed = static function (string $reason) use ($db): array {
            $db->commit();
            return ['state'=>'suppressed','reason'=>$reason,'queued'=>false,'sent'=>false];
        };
        if (!$row || !in_array($row['status'], ['draft','pending'], true)) return $suppressed('order_terminal');
        if ($row['grant'] === null) {
            return $suppressed('consent_unavailable');
        }
        $nowUtc = (string)$db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
        if (empty($row['expires_at_utc'])
            || (string)$row['expires_at_utc'] <= $nowUtc) return $suppressed('checkout_expired');
        $payment = $db->prepare("SELECT status FROM ticket_payment_attempts
            WHERE order_id=? AND status IN ('approved','pending','created') FOR UPDATE");
        $payment->execute([$input['order_id']]);
        $states = $payment->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('approved', $states, true)) return $suppressed('payment_confirmed');
        $stage = in_array('pending', $states, true) || in_array('created', $states, true)
            ? 'payment_open' : 'cart';
        $items = $db->prepare('SELECT ticket_type_id,quantity FROM ticket_order_items
            WHERE order_id=? ORDER BY id LIMIT 30');
        $items->execute([$input['order_id']]);
        $selection = $items->fetchAll(PDO::FETCH_ASSOC);
        if ($selection === []) return $suppressed('selection_unavailable');
        $idempotency = hash('sha256', $actor . ':' . $input['idempotency_key']);
        $lookup = $db->prepare('SELECT order_id,campaign_key,stage,created_at_utc FROM ticket_recovery_previews
            WHERE request_hash=? FOR UPDATE');
        $lookup->execute([$idempotency]);
        $previous = $lookup->fetch(PDO::FETCH_ASSOC);
        if ($previous) {
            if ((int)$previous['order_id'] !== $input['order_id']
                || $previous['campaign_key'] !== $input['campaign'])
                throw new DomainException('RECOVERY_KEY_CONFLICT');
            if ($previous['created_at_utc'] < $row['grant']['consented_at_utc']) {
                return $suppressed('consent_unavailable');
            }
            $db->commit();
            return ['state'=>'planned','replayed'=>true,'queued'=>false,'sent'=>false,
                'stage'=>$previous['stage'],'restore_hold'=>false];
        }
        $rate = $db->prepare("SELECT COUNT(*) AS weekly,
            SUM(created_at_utc>DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 24 HOUR)) AS daily
            FROM ticket_recovery_previews WHERE buyer_id=? AND event_id=?
              AND created_at_utc>DATE_SUB(UTC_TIMESTAMP(6),INTERVAL 7 DAY)");
        $rate->execute([(int)$row['buyer_id'],(int)$row['event_id']]);
        $counts = $rate->fetch(PDO::FETCH_ASSOC);
        if ((int)($counts['daily'] ?? 0)>0 || (int)($counts['weekly'] ?? 0)>=2)
            return $suppressed('frequency_limit');
        $insert = $db->prepare('INSERT INTO ticket_recovery_previews
            (order_id,buyer_id,event_id,campaign_key,request_hash,stage,retention_until_utc)
            VALUES (?,?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 30 DAY))');
        $insert->execute([$input['order_id'],$row['buyer_id'],$row['event_id'],
            $input['campaign'],$idempotency,$stage]);
        $db->commit();
        return ['state'=>'planned','replayed'=>false,'queued'=>false,'sent'=>false,
            'stage'=>$stage,'selection'=>$selection,'restore_hold'=>false,
            'template'=>brvtalRecoveryTemplate((string)$row['event_title'],(string)$row['event_slug'])];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
/** Service reads own their transaction; a legacy/discrepant projection never authorizes. */
function brvtalRecoveryReadGrant(PDO $db, int $buyer, int $event): ?array
{
    try {
        return BrvtalRecoveryConsentFixture::read($db, $buyer, $event);
    } catch (DomainException) {
        return null;
    }
}

/** Aggregate only current generation previews, not historical or unrelated orders. */
function brvtalRecoveryMetrics(PDO $db): array {
    if (!brvtalRecoverySynthetic($db)) return brvtalRecoveryLiveMetrics($db);
    $sql = "SELECT p.event_id,p.buyer_id,g.id AS grant_id,p.campaign_key,p.stage,COUNT(*) AS previews
        FROM ticket_recovery_previews p
        JOIN ticket_orders o ON o.id=p.order_id AND o.buyer_id=p.buyer_id AND o.event_id=p.event_id
            AND o.status IN ('draft','pending') AND o.expires_at_utc>UTC_TIMESTAMP(6)
        JOIN ticket_recovery_consent_grants g ON g.buyer_id=p.buyer_id AND g.event_id=p.event_id
            AND g.active_slot=1 AND p.created_at_utc>=g.consented_at_utc
        WHERE p.retention_until_utc>UTC_TIMESTAMP(6)
          AND NOT EXISTS (SELECT 1 FROM ticket_payment_attempts a
              WHERE a.order_id=o.id AND a.status='approved')
        GROUP BY p.event_id,p.buyer_id,g.id,p.campaign_key,p.stage ORDER BY p.event_id,p.campaign_key,p.stage";
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $totals = [];
    foreach ($rows as $row) {
        $grant = brvtalRecoveryReadGrant($db,(int)$row['buyer_id'],(int)$row['event_id']);
        if (!$grant || (int)$grant['id'] !== (int)$row['grant_id']) continue;
        unset($row['buyer_id'],$row['grant_id']);
        $key = json_encode([$row['event_id'],$row['campaign_key'],$row['stage']]);
        if (isset($totals[$key])) $totals[$key]['previews'] += $row['previews'];
        else $totals[$key] = $row;
    }
    return array_values($totals);
}

/** Revoke the observed generation via the service; legacy-only opt-out never grants. */
function brvtalRecoveryOptOut(PDO $db, int $buyerId, int $eventId): bool {
    if ($buyerId<1 || $eventId<1 || !brvtalRecoverySynthetic($db) || $db->inTransaction()) return false;
    $q=$db->prepare('SELECT id FROM ticket_recovery_consent_grants
        WHERE buyer_id=? AND event_id=? ORDER BY id DESC LIMIT 1');
    $q->execute([$buyerId,$eventId]);
    $id=$q->fetchColumn();
    if ($id!==false) {
        return BrvtalRecoveryConsentFixture::revoke($db,$buyerId,$eventId,(int)$id);
    }
    $db->beginTransaction();
    try {
        $buyer=$db->prepare("SELECT id FROM ticket_buyers WHERE id=? AND status='active'
            AND email_verified_at IS NOT NULL FOR UPDATE");
        $buyer->execute([$buyerId]);
        $locked=$buyer->fetchColumn();
        $q->execute([$buyerId,$eventId]);
        if (!$locked || $q->fetchColumn()!==false) { $db->rollBack(); return false; }
        $legacy=$db->prepare("SELECT event_id FROM ticket_recovery_consents
            WHERE buyer_id=? AND event_id=? AND BINARY policy_version LIKE 'marketing-%' FOR UPDATE");
        $legacy->execute([$buyerId,$eventId]);
        if (!$legacy->fetchColumn()) { $db->rollBack(); return false; }
        $db->prepare('UPDATE ticket_recovery_consents SET revoked_at_utc=UTC_TIMESTAMP(6)
            WHERE buyer_id=? AND event_id=? AND revoked_at_utc IS NULL')->execute([$buyerId,$eventId]);
        $db->commit();
        return true;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

/** #2133: build-ahead only; legal approval and a separate activation change are required. */
function brvtalRecoveryBuyerAllowed(PDO $db, int $buyerId, bool $lock = false): bool
{
    if (getenv('BRVTAL_RECOVERY_PREFERENCES_FIXTURE') !== '1'
        || !brvtalRecoverySynthetic($db) || $buyerId < 1
        || (int)($_SESSION['buyer_id'] ?? 0) !== $buyerId
        || isset($_SESSION['buyer_checkout_new_order'])) return false;
    $q = $db->prepare("SELECT id FROM ticket_buyers WHERE id=? AND status='active'
        AND email_verified_at IS NOT NULL" . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([$buyerId]);
    return $q->fetchColumn() !== false;
}

function brvtalRecoveryBuyerPreferences(PDO $db, int $buyerId): ?array
{
    if (!brvtalRecoveryBuyerAllowed($db,$buyerId)) return null;
    $q = $db->prepare("SELECT c.event_id,e.title AS event_title,c.revoked_at_utc
        FROM ticket_recovery_consents c JOIN events e ON e.id=c.event_id
        JOIN ticket_buyers b ON b.id=c.buyer_id AND b.status='active' AND b.email_verified_at IS NOT NULL
        WHERE c.buyer_id=? AND (BINARY c.policy_version LIKE 'marketing-%'
            OR BINARY c.policy_version=?) ORDER BY c.event_id");
    $q->execute([$buyerId,BrvtalRecoveryConsentFixture::policy()['version']]);
    return array_map(static fn(array $row): array => [
        'event_id'=>(int)$row['event_id'],'event_title'=>(string)$row['event_title'],
        'state'=>$row['revoked_at_utc']!==null?'revoked':
            (brvtalRecoveryReadGrant($db,$buyerId,(int)$row['event_id'])?'active':'unavailable'),
    ],$q->fetchAll(PDO::FETCH_ASSOC));
}

/** Session scope is checked here; the service revalidates and locks active identity. */
function brvtalRecoveryBuyerWithdraw(PDO $db, int $buyerId, int $eventId): bool
{
    return $eventId>0 && brvtalRecoveryBuyerAllowed($db,$buyerId)
        && brvtalRecoveryOptOut($db,$buyerId,$eventId);
}

/** #1983: one marketing reminder per order, queued only by authorized staff. */
/** New commercial flow stays disabled after source deploy until deliberately enabled. */
function brvtalRecoveryEnabled(): bool
{
    return getenv('BRVTAL_RECOVERY_ENABLED') === '1'
        && getenv('BRVTAL_INTEGRATION_TESTS') === '1'
        && getenv('BRVTAL_RECOVERY_CONSENT_FIXTURE') === '1';
}

function brvtalRecoveryWindow(): array
{
    $delay = getenv('BRVTAL_RECOVERY_DELAY_MINUTES');
    $window = getenv('BRVTAL_RECOVERY_WINDOW_MINUTES');
    $delay = $delay === false ? '5' : $delay; // checkout hold normally expires in 10 minutes
    $window = $window === false ? '1440' : $window;
    if (!ctype_digit($delay) || !ctype_digit($window)) return [0, 0];
    $min = (int)$delay; $max = (int)$window;
    return ($min >= 1 && $min <= 1440 && $max > $min && $max <= 10080)
        ? [$min, $max] : [0, 0];
}

/** Immutable, no tracking: the opaque /compra URL only exposes the existing order page. */
function brvtalRecoveryReminder(string $event, string $token): array
{
    if (!preg_match('/^[0-9a-f]{32}$/D', $token)) {
        throw new DomainException('RECOVERY_ORDER_TOKEN_INVALID');
    }
    $event = trim(preg_replace('/[\r\n\x00-\x1f]+/u', ' ', $event) ?? '');
    $event = mb_substr($event, 0, 120, 'UTF-8');
    if ($event === '') $event = 'tu evento';
    $link = 'https://www.brvtal.com.co/compra/' . $token;
    $optOut = 'https://www.brvtal.com.co/contact';
    $subject = 'BRVTAL | Tu compra sigue pendiente';
    $body = "Tu compra para {$event} todavía está pendiente.\n\n"
        . "Si deseas continuar, consulta tu pedido aquí:\n{$link}\n\n"
        . "Los cupos y precios pueden cambiar. Este mensaje no confirma el pago ni reserva boletas.\n\n"
        . "Recibes este recordatorio comercial porque aceptaste comunicaciones del evento. "
        . "Puedes solicitar la baja de estos mensajes en {$optOut}.\n\nBRVTAL";
    $safeEvent = htmlspecialchars($event, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeLink = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = '<!doctype html><html lang="es"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        . '<body style="margin:0;background:#111;color:#f7f7f7;font:16px/1.6 Arial,sans-serif">'
        . '<main style="max-width:600px;margin:auto;padding:32px 20px">'
        . '<h1 style="font-size:27px;margin:0 0 20px">Tu compra sigue pendiente</h1>'
        . '<p>Puedes volver a consultar tu compra para ' . $safeEvent . '.</p>'
        . '<p><a style="display:inline-block;padding:14px 18px;background:#ff2038;color:#090b0d;'
        . 'text-decoration:none;font-weight:bold" href="' . $safeLink . '">Consultar mi compra</a></p>'
        . '<p>Los cupos y precios pueden cambiar. Este aviso no confirma pagos ni reservas.</p>'
        . '<p style="font-size:13px;color:#b5bcc3">Es un recordatorio comercial solicitado. '
        . 'Puedes <a style="color:#f7f7f7" href="' . $optOut . '">solicitar la baja</a> '
        . 'de comunicaciones de marketing.</p>'
        . '<p>BRVTAL · RAVE TILL GRAVE</p></main></body></html>';
    return ['subject'=>$subject, 'text'=>$body, 'html'=>$html, 'link'=>$link];
}


/**
 * Locked snapshot for callers already in a transaction (including the mail worker).
 * The service owns standalone transactions; never nest it or infer a grant from a projection.
 */
function brvtalRecoveryLockedGrant(PDO $db, array $order): ?array
{
    if ($order['buyer_status'] !== 'active' || !$order['email_verified_at']) return null;
    $q=$db->prepare('SELECT g.* FROM ticket_recovery_consent_grants g
        WHERE g.buyer_id=? AND g.event_id=? ORDER BY g.id DESC LIMIT 1 FOR UPDATE');
    $scope=[$order['buyer_id'],$order['event_id']];
    $q->execute($scope);
    $grant=$q->fetch(PDO::FETCH_ASSOC);
    if (!$grant || (int)$grant['active_slot']!==1
        || $grant['policy_version']!==BrvtalRecoveryConsentFixture::policy()['version']
        || !in_array($grant['origin'],['checkout','account'],true)
        || $grant['revoked_at_utc']!==null) return null;
    $q=$db->prepare('SELECT policy_version,consented_at_utc,expires_at_utc,revoked_at_utc
        FROM ticket_recovery_consents WHERE buyer_id=? AND event_id=? FOR UPDATE');
    $q->execute($scope);
    $projection=$q->fetch(PDO::FETCH_ASSOC);
    if (!$projection) return null;
    foreach ($projection as $field=>$value) if ($grant[$field]!==$value) return null;
    $now=(string)$db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
    if ($grant['consented_at_utc']>$now || $grant['expires_at_utc']<=$now
        || $grant['expires_at_utc']<=$grant['consented_at_utc']) return null;
    $clock=new DateTimeImmutable($now,new DateTimeZone('UTC'));
    $zone=new DateTimeZone('America/Bogota');
    $event=['status'=>$order['event_status'],'event_date'=>$order['event_date'],'published_at'=>$order['published_at']];
    if (strtolower(trim((string)$event['status']))==='sold_out' || empty($event['event_date'])) return null;
    foreach (['event_date','published_at'] as $field) {
        if ($field==='published_at' && $event[$field]===null) continue;
        $date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',(string)$event[$field],$zone);
        if (!$date || $date->format('Y-m-d H:i:s')!==$event[$field]
            || ($field==='event_date' && $date<=$clock)) return null;
        $event[$field]=$date->format(DateTimeInterface::ATOM);
    }
    return brvtal_public_event_allows_ticketing($event,$clock->setTimezone($zone))?$grant:null;
}

/** Keep the existing order/identity lock before consent and outbox. */
function brvtalRecoveryLockedOrder(PDO $db, int|string $orderId): array|false
{
    $q=$db->prepare('SELECT o.id,o.buyer_id,o.event_id,o.status,o.created_at_utc,o.expires_at_utc,
        LOWER(HEX(o.public_id)) AS public_token FROM ticket_orders o WHERE o.id=? FOR UPDATE');
    $q->execute([$orderId]);
    $order=$q->fetch(PDO::FETCH_ASSOC);
    if (!$order) return false;
    $q=$db->prepare('SELECT email,status AS buyer_status,email_verified_at FROM ticket_buyers WHERE id=? FOR UPDATE');
    $q->execute([$order['buyer_id']]);
    $buyer=$q->fetch(PDO::FETCH_ASSOC);
    $q=$db->prepare('SELECT title AS event_title,slug AS event_slug,status AS event_status,event_date,published_at
        FROM events WHERE id=?');
    $q->execute([$order['event_id']]);
    $event=$q->fetch(PDO::FETCH_ASSOC);
    if (!$buyer || !$event) return false;
    $order+=$buyer+$event;
    $order['grant']=brvtalRecoveryLockedGrant($db,$order);
    return $order;
}

function brvtalRecoveryEligibilityReason(PDO $db, array|false $order, int $minAge, int $maxAge): ?string
{
    if (!$order || $order['status'] !== 'pending') return 'order_not_pending';
    if (empty($order['expires_at_utc'])) return 'checkout_expired';
    if (empty($order['created_at_utc'])) return 'outside_window';
    $utc = new DateTimeZone('UTC');
    $now = new DateTimeImmutable('now', $utc);
    $created = new DateTimeImmutable((string)$order['created_at_utc'], $utc);
    $expiry = new DateTimeImmutable((string)$order['expires_at_utc'], $utc);
    if ($expiry <= $now) return 'checkout_expired';
    if ($created > $now->modify("-{$minAge} minutes")
        || $created < $now->modify("-{$maxAge} minutes")) {
        return 'outside_window';
    }
    if ($order['grant'] === null || !filter_var($order['email'], FILTER_VALIDATE_EMAIL)) {
        return 'consent_unavailable';
    }
    $payment = $db->prepare("SELECT id FROM ticket_payment_attempts
        WHERE order_id=? AND status='approved' LIMIT 1 FOR UPDATE");
    $payment->execute([$order['id']]);
    if ($payment->fetchColumn()) return 'payment_confirmed';
    return null;
}

/** Only a scoped transactional receipt disambiguates the historical shared key. */
function brvtalRecoveryDispatchReason(PDO $db, array $job, bool $historyReady): ?string
{
    if (!preg_match('/^order:([1-9][0-9]*):(abandoned_checkout|reminder)$/D',
        (string)$job['message_key'], $match)
        || $job['related_ref'] !== 'order:' . $match[1]) {
        return 'recovery_relation_invalid';
    }
    if ($match[2] === 'reminder') {
        if (!$historyReady) return 'legacy_reminder_undetermined';
        $proof = $db->prepare("SELECT 1 FROM ticket_mail_history h
            JOIN ticket_orders o ON o.id=h.order_id AND o.event_id=h.event_id AND o.buyer_id=h.buyer_id
            WHERE h.outbox_id=? AND h.message_key=? AND h.order_id=?
              AND h.template_key='reminder' AND h.actor_kind='system' LIMIT 1 FOR UPDATE");
        $proof->execute([$job['id'], $job['message_key'], $match[1]]);
        return $proof->fetchColumn() ? null : 'legacy_reminder_undetermined';
    }
    if (!brvtalRecoveryEnabled() || !brvtalRecoverySynthetic($db)) return 'recovery_disabled';
    [$minAge, $maxAge] = brvtalRecoveryWindow();
    if ($minAge === 0) return 'window_unavailable';
    $order = brvtalRecoveryLockedOrder($db, $match[1]);
    $reason = brvtalRecoveryEligibilityReason($db, $order, $minAge, $maxAge);
    if ($reason !== null) return $reason;
    // Never send to a stale queued address after the current buyer email changes.
    if (strcasecmp((string)$order['email'], (string)$job['recipient_email']) !== 0) {
        return 'recovery_recipient_changed';
    }
    // No immutable generation envelope yet. A new grant cannot rehabilitate an old job.
    return 'recovery_generation_unbound';
}

/** Only queue. The CLI mail worker performs delivery under existing transport gates. */
function brvtalRecoverySend(PDO $db, int $actor, string $role, array $input, ?array $mailState = null): array
{
    $input = brvtalRecoveryInput($input);
    if ($actor < 1 || !brvtalTicketingCan($role, 'mail')
        || !brvtalTicketingCan($role, 'buyers')) throw new DomainException('FORBIDDEN');
    if (!brvtalRecoveryEnabled() || !brvtalRecoverySynthetic($db)) {
        return ['state'=>'suppressed','reason'=>'recovery_disabled','queued'=>false];
    }
    $mode = $mailState ?? brvtal_ticket_mail_status();
    if (($mode['ready'] ?? false) !== true || !in_array($mode['mode'] ?? '', ['test','live'], true)) {
        return ['state'=>'suppressed', 'reason'=>'mail_unavailable', 'queued'=>false];
    }
    [$minAge, $maxAge] = brvtalRecoveryWindow();
    if ($minAge === 0) return ['state'=>'suppressed', 'reason'=>'window_unavailable', 'queued'=>false];

    $db->beginTransaction();
    try {
        $suppress = static function (string $reason) use ($db): array {
            $db->commit();
            return ['state'=>'suppressed','reason'=>$reason,'queued'=>false];
        };
        $order = brvtalRecoveryLockedOrder($db, $input['order_id']);
        $reason = brvtalRecoveryEligibilityReason($db, $order, $minAge, $maxAge);
        if ($reason !== null) return $suppress($reason);
        $key = 'order:' . $input['order_id'] . ':abandoned_checkout';
        $prior = $db->prepare('SELECT id FROM ticket_mail_outbox WHERE message_key=? LIMIT 1 FOR UPDATE');
        $prior->execute([$key]);
        if ($prior->fetchColumn()) return $suppress('already_reminded');
        // The old key is shared with the paid-event template. Never infer its purpose
        // from the order's current state or replay a possibly delivered legacy message.
        $prior->execute(['order:' . $input['order_id'] . ':reminder']);
        if ($prior->fetchColumn()) return $suppress('legacy_reminder_undetermined');
        if (($mode['mode'] ?? '') === 'test') {
            if (!function_exists('brvtal_ticket_test_recipient_allowed')) {
                require_once __DIR__ . '/ticketing_resend.php';
            }
            if (!brvtal_ticket_test_recipient_allowed((string)$order['email'])) {
                return $suppress('test_recipient_blocked');
            }
        }
        $message = brvtalRecoveryReminder((string)$order['event_title'], (string)$order['public_token']);
        if (!function_exists('brvtal_ticket_mail_enqueue')) {
            require_once __DIR__ . '/ticketing_mail_outbox.php';
        }
        $mailId = brvtal_ticket_mail_enqueue($db, $key, 'order:' . $input['order_id'],
            (string)$order['email'], $message['subject'], $message['text'],
            $message['html'], 'reminder');
        $db->commit();
        return ['state'=>'queued', 'queued'=>true, 'replayed'=>false, 'mail_id'=>$mailId];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Aggregated operational results, without leaking buyer data or bearer URLs. */
function brvtalRecoveryLiveMetrics(PDO $db): array
{
    // A scoped history receipt proves an event reminder, not the old shared key alone.
    $historyReady = (int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ticket_mail_history'")->fetchColumn() === 1;
    $eventReceipt = $historyReady ? " AND NOT EXISTS (SELECT 1 FROM ticket_mail_history h
        WHERE h.outbox_id=m.id AND h.message_key=m.message_key AND h.order_id=o.id
          AND h.event_id=o.event_id AND h.buyer_id=o.buyer_id AND h.template_key='reminder'
          AND h.actor_kind='system')" : '';
    $sql = "SELECT o.event_id,
        SUM(m.message_key=CONCAT('order:',o.id,':abandoned_checkout')) AS reminders,
        SUM(m.message_key=CONCAT('order:',o.id,':abandoned_checkout') AND m.state IN ('queued','retry','sending')) AS queued,
        SUM(m.message_key=CONCAT('order:',o.id,':abandoned_checkout') AND m.state='accepted') AS accepted,
        SUM(m.message_key=CONCAT('order:',o.id,':abandoned_checkout') AND m.state IN ('failed','dead')) AS failed,
        SUM(m.message_key=CONCAT('order:',o.id,':reminder')) AS legacy_undetermined
        FROM ticket_mail_outbox m
        JOIN ticket_orders o ON m.related_ref=CONCAT('order:',o.id)
        WHERE m.message_key=CONCAT('order:',o.id,':abandoned_checkout')
           OR (m.message_key=CONCAT('order:',o.id,':reminder')" . $eventReceipt . ")
        GROUP BY o.event_id ORDER BY o.event_id";
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}
