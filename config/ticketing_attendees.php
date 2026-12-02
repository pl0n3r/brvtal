<?php
declare(strict_types=1);

require_once __DIR__.'/ticketing_checkin.php';
require_once __DIR__.'/ticketing_entry_holders.php';

function brvtalAttendeesFixture(mixed $database): bool
{
    return getenv('BRVTAL_TICKET_ATTENDEES_FIXTURE') === '1'
        && is_string($database) && preg_match('/^brvtal_test_[a-zA-Z0-9_]+$/D', $database) === 1;
}

function brvtalAttendeesPositive(string $value): int
{
    if (!ctype_digit($value) || (int)$value < 1 || (string)(int)$value !== $value) {
        throw new InvalidArgumentException('INVALID_FILTER');
    }
    return (int)$value;
}

/** Event-scoped support folios are not QR public IDs or credentials. */
function brvtalAttendeesFilters(array $raw): array
{
    foreach ($raw as $key=>$value) {
        if (!in_array($key,['event_id','ticket_type_id','status','folio','cursor','limit'],true)
            || !is_string($value) || strlen($value)>48) throw new InvalidArgumentException('INVALID_FILTER');
    }
    $event=brvtalAttendeesPositive($raw['event_id']??'');
    $limit=brvtalAttendeesPositive($raw['limit']??'20');
    $status=$raw['status']??'';
    if ($limit>50 || !in_array($status,['','issued','used','revoked','refunded','unknown'],true)
        || (isset($raw['folio']) && isset($raw['cursor']))) throw new InvalidArgumentException('INVALID_FILTER');
    $f=['event_id'=>$event,'limit'=>$limit,'status'=>$status,
        'ticket_type_id'=>isset($raw['ticket_type_id'])?brvtalAttendeesPositive($raw['ticket_type_id']):null];
    foreach (['folio','cursor'] as $key) {
        $f[$key]=null;
        if (!isset($raw[$key])) continue;
        if (!preg_match('/^E([1-9][0-9]*)-([1-9][0-9]*)$/D',$raw[$key],$m)) {
            throw new InvalidArgumentException('INVALID_FILTER');
        }
        $scope=brvtalAttendeesPositive($m[1]);
        $id=brvtalAttendeesPositive($m[2]);
        $f[$key]=$scope===$event?$id:0;
    }
    return $f;
}

function brvtalAttendeesExists(PDO $db,string $sql,array $params): bool
{
    $q=$db->prepare($sql); $q->execute($params);
    return $q->fetchColumn()!==false;
}

function brvtalAttendeesRole(PDO $db,int $actor): void
{
    $q=$db->prepare('SELECT staff_role FROM admins WHERE id=? AND is_active=1');
    $q->execute([$actor]);
    if ($actor<1 || !brvtalTicketingCan((string)$q->fetchColumn(),'door')) {
        throw new DomainException('FORBIDDEN');
    }
}

/** Historical read, not a second admission decision; no credential material is selected. */
function brvtalAttendeesStatus(PDO $db,array $row,int $event): array
{
    $id=(int)$row['id']; $order=(int)$row['order_id']; $item=(int)$row['order_item_id'];
    $unknown=['kind'=>'unknown','status'=>'unknown'];
    if (!$order || !$row['type_id']) return $unknown;
    // Reuse canonical holder scope but do not project buyer/holder IDs, source or verification.
    // Legal approval is required even for a display name; legacy does not imply an attendee.
    try {
        brvtal_ticket_entry_holder($db,$id,$event,$order,$item);
    } catch (DomainException|RuntimeException) {
        return $unknown;
    }
    $state=$row['entry_status'];
    $courtesy=$row['invite_id']!==null;
    if ($courtesy && (!(bool)$row['courtesy_scope'] || $row['invite_status']!==$state)) return $unknown;
    $kind=$courtesy?'courtesy':'purchase';
    $active=(bool)$row['active_credential'];
    $verified=match($state) {
        'issued'=>$active && ($courtesy
            ? (bool)$row['courtesy_issued']
            : brvtalTicketCheckinPaid($db,$row,$event)),
        'used'=>$row['used_at_utc']!==null && (bool)$row['accepted_scan'],
        'revoked'=>$row['revoked_at_utc']!==null && !$active,
        'refunded'=>$row['revoked_at_utc']!==null && !$active && !$courtesy && (bool)$row['refund_proof'],
        default=>false,
    };
    return ['kind'=>$kind,'status'=>$verified?$state:'unknown'];
}

/** Bound both returned rows and inspected candidates. A filtered page may be empty with a cursor. */
function brvtalAttendeesRead(PDO $db,int $actor,array $raw,?string $ip=null): array
{
    if (!brvtalAttendeesFixture($db->query('SELECT DATABASE()')->fetchColumn()) || $db->inTransaction()) {
        throw new DomainException('FORBIDDEN');
    }
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->beginTransaction();
    try {
        brvtalAttendeesRole($db,$actor);
        if ($ip!==null) brvtalTicketCheckinRate($actor,$ip,null,__DIR__.'/../storage/rate_limits/ticket_attendees');
        $f=brvtalAttendeesFilters($raw);
        $event=$f['event_id'];
        $empty=['rows'=>[],'has_more'=>false,'next_cursor'=>null];
        if ($f['folio']===0 || $f['cursor']===0 || ($f['cursor']!==null
            && !brvtalAttendeesExists($db,'SELECT 1 FROM ticket_entries WHERE event_id=? AND id=?',[$event,$f['cursor']]))) {
            $db->commit(); return $empty;
        }
        $where=['e.event_id=?']; $params=[$event];
        foreach (['ticket_type_id'=>'e.ticket_type_id=?','folio'=>'e.id=?','cursor'=>'e.id<?'] as $key=>$sql) {
            if ($f[$key]!==null) { $where[]=$sql; $params[]=$f[$key]; }
        }
        // The fixture installs the actual additive proof tables. Missing schema fails closed.
        $q=$db->prepare("SELECT e.id,e.event_id,e.order_item_id,e.ticket_type_id,e.status AS entry_status,
            e.used_at_utc,e.revoked_at_utc,o.id AS order_id,t.id AS type_id,c.id AS invite_id,c.status AS invite_status,
            (c.event_id=e.event_id AND c.ticket_type_id=e.ticket_type_id AND c.order_id=o.id AND c.origin='courtesy') AS courtesy_scope,
            (o.status='draft' AND o.total_cop=0 AND EXISTS(SELECT 1 FROM ticket_inventory_holds h
                WHERE h.order_id=o.id AND h.event_id=e.event_id AND h.ticket_type_id=e.ticket_type_id
                AND h.kind='courtesy' AND h.status='consumed') AND NOT EXISTS(SELECT 1 FROM ticket_payment_attempts a
                WHERE a.order_id=o.id)) AS courtesy_issued,
            EXISTS(SELECT 1 FROM ticket_entry_credentials cr WHERE cr.entry_id=e.id AND cr.status='active') AS active_credential,
            EXISTS(SELECT 1 FROM ticket_checkins ck WHERE ck.entry_id=e.id AND ck.event_id=e.event_id
                AND ck.outcome='accepted') AS accepted_scan,
            EXISTS(SELECT 1 FROM ticket_refund_entries x JOIN ticket_refunds r ON r.id=x.refund_id
                JOIN ticket_refund_adjustments a ON a.refund_id=r.id AND a.event_id=r.event_id AND a.order_id=r.order_id
                WHERE x.entry_id=e.id AND r.event_id=e.event_id AND r.order_id=o.id AND r.status='refunded') AS refund_proof
            FROM ticket_entries e LEFT JOIN event_ticket_types t ON t.id=e.ticket_type_id AND t.event_id=e.event_id
            LEFT JOIN ticket_order_items i ON i.id=e.order_item_id AND i.event_id=e.event_id
                AND i.ticket_type_id=e.ticket_type_id AND e.unit_number BETWEEN 1 AND i.quantity
            LEFT JOIN ticket_orders o ON o.id=i.order_id AND o.event_id=e.event_id
            LEFT JOIN ticket_courtesy_invites c ON c.entry_id=e.id
            WHERE ".implode(' AND ',$where).' ORDER BY e.id DESC LIMIT 51');
        $q->execute($params); $candidates=$q->fetchAll(PDO::FETCH_ASSOC);
        $rows=[]; $scanned=0; $last=null;
        foreach ($candidates as $row) {
            if ($scanned>=50 || count($rows)>=$f['limit']) break;
            $scanned++; $last='E'.$event.'-'.(int)$row['id'];
            $proof=brvtalAttendeesStatus($db,$row,$event);
            if ($f['status']!=='' && $proof['status']!==$f['status']) continue;
            $rows[]=['folio'=>$last,'ticket_type_id'=>$row['type_id']===null?null:(int)$row['type_id']]+$proof;
        }
        $more=count($candidates)>$scanned;
        $db->commit();
        return ['rows'=>$rows,'has_more'=>$more,'next_cursor'=>$more?$last:null];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
