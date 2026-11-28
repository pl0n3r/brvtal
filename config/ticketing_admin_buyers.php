<?php
declare(strict_types=1);
require_once __DIR__ . '/ticketing_finance.php';
require_once __DIR__ . '/ticketing_staff_permissions.php';

function brvtalBuyerAdminFixtureName(mixed $name): bool
{
    return getenv('BRVTAL_INTEGRATION_TESTS') === '1' && is_string($name)
        && preg_match('/^brvtal_test[A-Za-z0-9_]*$/D', $name) === 1;
}

function brvtalBuyerAdminFilters(array $raw): array
{
    foreach ($raw as $key => $value) {
        if (!in_array($key, ['buyer_id','event_id','from','to','cursor','limit'], true)
            || !is_string($value)) throw new InvalidArgumentException('INVALID_FILTER');
    }
    $filter = brvtalTicketAdminFilters(array_intersect_key($raw, array_flip(['event_id','from','to','cursor'])));
    foreach (['buyer_id','limit'] as $key) {
        $value = $raw[$key] ?? ($key === 'limit' ? '20' : '');
        if (!ctype_digit($value) || (int)$value < 1 || (string)(int)$value !== $value
            || ($key === 'limit' && (int)$value > 50)) throw new InvalidArgumentException('INVALID_FILTER');
        $filter[$key] = (int)$value;
    }
    return $filter;
}

/** Only static SQL from this service; values are always bound. */
function brvtalBuyerAdminRows(PDO $db, string $sql, array $params): array
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** One bounded set of the buyer's orders; never query another buyer's relationships. */
function brvtalBuyerAdminFinance(PDO $db, array $orders, array $selected, string $from, string $to): array
{
    if (!$selected) return ['orders'=>0,'verified_orders'=>0,'verified_collected_cop'=>0,
        'gross_cop'=>0,'refund_cop'=>0,'refund_in_period_cop'=>0,'net_after_refunds_cop'=>0,
        'unverified_orders'=>0,'discrepancy_count'=>0,'unavailable_count'=>0];
    $ids = array_column($orders, 'id');
    $in = implode(',', array_fill(0, count($ids), '?'));
    $items = brvtalBuyerAdminRows($db, "SELECT order_id,ticket_type_id,quantity,subtotal_cop,ticket_name_snapshot
        FROM ticket_order_items WHERE order_id IN ($in)", $ids);
    $evidence = brvtalFinanceChannelEvidence($db, $orders);
    $hasRefunds = brvtalTicketAdminHasTable($db, 'ticket_refunds')
        && brvtalTicketAdminHasTable($db, 'ticket_refund_adjustments');
    $refunds = [];
    $start = $from === '' ? null : brvtalFinanceCalendarBound($from, false);
    $end = $to === '' ? null : brvtalFinanceCalendarBound($to, true);
    if ($hasRefunds) {
        $rows = brvtalBuyerAdminRows($db, "SELECT a.refund_id,a.order_id,a.event_id,a.amount_cop,a.recorded_at_utc
            FROM ticket_refund_adjustments a JOIN ticket_refunds r ON r.id=a.refund_id
            AND r.order_id=a.order_id AND r.event_id=a.event_id AND r.status='refunded'
            WHERE a.order_id IN ($in)", $ids);
        foreach ($rows as $row) {
            if ($end !== null && $row['recorded_at_utc'] >= $end) continue;
            $row['in_period'] = $start === null || $row['recorded_at_utc'] >= $start;
            $refunds[(int)$row['order_id']][] = $row;
        }
    }
    $events = brvtalFinanceSummarize($selected, $items, $evidence['attempts'], $evidence['sales'],
        $refunds, $hasRefunds, $evidence['by_order']);
    $total = ['orders'=>count($selected),'verified_orders'=>0,'verified_collected_cop'=>0,
        'gross_cop'=>0,'refund_cop'=>0,'refund_in_period_cop'=>0,'net_after_refunds_cop'=>0,
        'unverified_orders'=>0,'discrepancy_count'=>0,'unavailable_count'=>0];
    foreach ($events as $event) {
        $total['verified_orders'] += $event['paid_orders'];
        $total['verified_collected_cop'] += $event['approved_cop'] + $event['pos_cop'];
        $total['unverified_orders'] += $event['unverified_orders'];
        foreach (['gross_cop','refund_cop','refund_in_period_cop','net_after_refunds_cop'] as $key) {
            $total[$key] = brvtalFinanceAdd($total[$key], $event[$key]);
        }
        foreach ($event['discrepancies'] as $discrepancy) {
            $key = $discrepancy['state'] === 'unavailable' ? 'unavailable_count' : 'discrepancy_count';
            $total[$key]++;
        }
    }
    // Canonical evidence may prove only a subset. Do not advertise a complete net in that case.
    if ($total['unverified_orders'] || $total['discrepancy_count'] || $total['unavailable_count']) {
        $total['net_after_refunds_cop'] = null;
    }
    return $total;
}

function brvtalBuyerAdminReferenceIds(PDO $db, string $table, string $sql, int $orderId): ?array
{
    if (!brvtalTicketAdminHasTable($db, $table)) return null;
    $rows = brvtalBuyerAdminRows($db, $sql, [$orderId]);
    return ['ids'=>array_map(intval(...), array_column(array_slice($rows, 0, 25), 'id')),
        'has_more'=>count($rows) > 25];
}

function brvtalBuyerAdminRelations(PDO $db, int $orderId, string $role): array
{
    $refs = [];
    if (brvtalTicketingCan($role, 'entries')) {
        $refs['entries'] = brvtalBuyerAdminReferenceIds($db, 'ticket_entries',
            'SELECT e.id FROM ticket_entries e JOIN ticket_order_items i ON i.id=e.order_item_id
             WHERE i.order_id=? ORDER BY e.id DESC LIMIT 26', $orderId);
    }
    if (brvtalTicketingCan($role, 'finance') || brvtalTicketingCan($role, 'refund')) {
        $refs['refunds'] = brvtalBuyerAdminReferenceIds($db, 'ticket_refunds',
            'SELECT id FROM ticket_refunds WHERE order_id=? ORDER BY id DESC LIMIT 26', $orderId);
    }
    if (brvtalTicketingCan($role, 'mail')) {
        $refs['mail'] = brvtalBuyerAdminReferenceIds($db, 'ticket_mail_history',
            'SELECT id FROM ticket_mail_history WHERE order_id=? ORDER BY id DESC LIMIT 26', $orderId);
    }
    return $refs;
}

/** #1671: fixture-only, with database-derived active staff authority and a read-only snapshot. */
function brvtalBuyerAdminRead(PDO $db, array $raw, int $adminId): array
{
    if (!brvtalBuyerAdminFixtureName($db->query('SELECT DATABASE()')->fetchColumn())) {
        throw new DomainException('BUYER_DETAIL_DISABLED');
    }
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->beginTransaction();
    try {
        $staff = brvtalBuyerAdminRows($db, 'SELECT staff_role FROM admins WHERE id=? AND is_active=1', [$adminId]);
        $role = (string)($staff[0]['staff_role'] ?? '');
        if ($adminId < 1 || !brvtalTicketingCan($role, 'buyers')) throw new DomainException('FORBIDDEN');
        $f = brvtalBuyerAdminFilters($raw);
        $buyer = brvtalBuyerAdminRows($db, 'SELECT id,email,status,created_at FROM ticket_buyers WHERE id=?', [$f['buyer_id']]);
        if (!$buyer) throw new OutOfBoundsException('BUYER_NOT_FOUND');
        $identity = $buyer[0];
        $identity['id'] = (int)$identity['id'];
        $result = ['buyer'=>$identity,'timezone'=>'America/Bogota','scope'=>[
            'event_id'=>$f['event_id'],'from'=>$f['from'] ?: null,'to'=>$f['to'] ?: null]];
        if (brvtalTicketingCan($role, 'orders')) {
            $orders = brvtalBuyerAdminRows($db, 'SELECT id,event_id,status,currency,total_cop,created_at_utc
                FROM ticket_orders WHERE buyer_id=? ORDER BY id DESC LIMIT 5001', [$f['buyer_id']]);
            if (count($orders) > 5000) throw new LengthException('BUYER_RANGE_TOO_LARGE');
            $start = $f['from'] === '' ? null : brvtalFinanceCalendarBound($f['from'], false);
            $end = $f['to'] === '' ? null : brvtalFinanceCalendarBound($f['to'], true);
            $selected = array_values(array_filter($orders, static fn(array $row): bool =>
                ($f['event_id'] === null || (int)$row['event_id'] === $f['event_id'])
                && ($start === null || $row['created_at_utc'] >= $start)
                && ($end === null || $row['created_at_utc'] < $end)));
            if (brvtalTicketingCan($role, 'finance')) {
                $result['lifetime'] = brvtalBuyerAdminFinance($db, $orders, $orders, '', '');
                $result['cohort'] = brvtalBuyerAdminFinance($db, $orders, $selected, $f['from'], $f['to']);
            }
            $page = array_values(array_filter($selected, static fn(array $row): bool =>
                $f['cursor'] === null || (int)$row['id'] < $f['cursor']));
            $more = count($page) > $f['limit'];
            $page = array_slice($page, 0, $f['limit']);
            foreach ($page as &$row) {
                $row['id'] = (int)$row['id'];
                $row['event_id'] = (int)$row['event_id'];
                $row['total_cop'] = (int)$row['total_cop'];
                $row['relations'] = brvtalBuyerAdminRelations($db, $row['id'], $role);
            }
            unset($row);
            $result['orders'] = ['rows'=>$page,'next_cursor'=>$more ? $page[count($page)-1]['id'] : null];
        }
        $db->commit();
        return $result;
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
