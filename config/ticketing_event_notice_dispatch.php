<?php
declare(strict_types=1);
require_once __DIR__.'/ticketing_event_notice_confirm.php';
require_once __DIR__.'/ticketing_mail_outbox.php';

/** Isolated quota namespace: same limiter and limits, no real mailbox or shared production state. */
function brvtalNoticeFixtureQuota(string $database): string
{
    return sys_get_temp_dir().'/brvtal-notice-quota-'.hash('sha256', $database).'.json';
}

function brvtalNoticeDispatchKey(PDO $db): string
{
    $key=(string)getenv('BRVTAL_EVENT_NOTICE_FIXTURE_HMAC_KEY');
    if (getenv('BRVTAL_INTEGRATION_TESTS')!=='1'||getenv('BRVTAL_TEST_DB_HOST')!=='127.0.0.1'
        ||getenv('BRVTAL_EVENT_NOTICE_FIXTURE_POLICY')!==BRVTAL_NOTICE_POLICY
        ||!preg_match('/^[a-f0-9]{64}$/D', $key)
        ||!preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D', (string)$db->query('SELECT DATABASE()')->fetchColumn())
        ||!str_starts_with((string)$db->getAttribute(PDO::ATTR_CONNECTION_STATUS), '127.0.0.1')) {
        throw new DomainException('NOTICE_SANDBOX_ONLY');
    }
    return hex2bin($key);
}

/** Verify the immutable commitment, not the current published pointer or a new audience. */
function brvtalNoticeDispatchSnapshot(PDO $db, int $notice, int $revision, string $key): array
{
    $series=brvtalNoticeRow($db, 'SELECT * FROM ticket_event_notices WHERE id=? FOR UPDATE', [$notice]);
    if (!$series) {
        throw new DomainException('NOTICE_CONFLICT');
    }
    $event=brvtalNoticeRow($db, 'SELECT id,title,event_date,venue,venue_address,city,status,visibility,updated_at
        FROM events WHERE id=? FOR UPDATE', [$series['event_id']]);
    $incident=brvtalNoticeRow($db, 'SELECT cause,declared_at_utc,owner_admin_id FROM ticket_refund_event_decisions
        WHERE event_id=? FOR UPDATE', [$series['event_id']]);
    $r=brvtalNoticeRow($db, 'SELECT * FROM ticket_event_notice_revisions WHERE notice_id=?
        ORDER BY revision DESC LIMIT 1 FOR UPDATE', [$notice]);
    if (!$event||!$incident||!$r||(int)$r['revision']!==$revision||(int)$r['confirmed']!==1
        ||$r['cancelled_at_utc']!==null||$r['policy_version']!==BRVTAL_NOTICE_POLICY
        ||(int)$r['audience_hmac_version']!==BRVTAL_NOTICE_HMAC_VERSION
        ||$incident['cause']!==$series['cause']||$incident['declared_at_utc']!==$series['decision_declared_at_utc']) {
        throw new DomainException('NOTICE_CONFLICT');
    }
    $admin=brvtalNoticeRow($db, 'SELECT staff_role,is_active FROM admins WHERE id=? FOR UPDATE',
        [$r['confirmed_by_admin_id']]);
    $role=(string)($admin['staff_role']??'');
    if ((int)($admin['is_active']??0)!==1||!brvtalTicketingCan($role, 'refund')||!brvtalTicketingCan($role, 'mail'))
        throw new DomainException('NOTICE_FORBIDDEN');
    $q=$db->prepare('SELECT buyer_id,witness_order_id,LOWER(HEX(recipient_hmac)) AS hmac,intent_state,outbox_id
        FROM ticket_event_notice_recipients WHERE notice_id=? AND revision=? ORDER BY buyer_id LIMIT 201 FOR UPDATE');
    $q->execute([$notice, $revision]);
    $rows=$q->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)>BRVTAL_NOTICE_ORDER_LIMIT||count($rows)!==(int)$r['audience_count'])
        throw new DomainException('NOTICE_CONFLICT');
    $proof=array_map(static fn(array $x)=>['buyer_id'=>(int)$x['buyer_id'], 'order_id'=>(int)$x['witness_order_id'],
        'hmac'=>$x['hmac']], $rows);
    $identity=[$r['template_key'], (int)$r['template_id'], (int)$r['template_version_id'],
        $r['template_first_published_at_utc']];
    try {
        $render=brvtal_mail_delivery_render($db, $identity[0], ['event'=>$event['title'],
            'link'=>'https://www.brvtal.com.co/buyer/'], 'ticketing', $identity[2]);
        $hmac=brvtalNoticeHmac('audience', [$event, $incident, $notice, $revision, BRVTAL_NOTICE_POLICY, $role, $identity,
            hash('sha256', json_encode($render, JSON_THROW_ON_ERROR)), $proof], $key);
    } catch (Throwable) {
        throw new DomainException('NOTICE_SNAPSHOT_UNAVAILABLE');
    }
    if (!hash_equals($r['audience_hmac'], $hmac)) {
        throw new DomainException('NOTICE_SNAPSHOT_UNAVAILABLE');
    }
    $snapshot=brvtalNoticeSnapshot($db, (int)$event['id'], $role);
    if ($snapshot['preview']['state']!=='known'||$snapshot['preview']['cause']!==$series['cause'])
        throw new DomainException('NOTICE_AUDIENCE_UNKNOWN');
    return ['event'=>(int)$event['id'], 'render'=>$render, 'rows'=>$rows,
        'candidates'=>array_column($snapshot['candidates'], null, 'buyer_id')];
}

function brvtalNoticeDispatchIntent(PDO $db, array $scope, array $row, int $notice, int $revision, string $key): array
{
    $buyer=(int)$row['buyer_id'];
    $candidate=$scope['candidates'][$buyer]??null;
    if (!$candidate||!preg_match('/@example\.(?:test|invalid)$/D', $candidate['mailbox'])
        ||(int)$candidate['witness_order_id']!==(int)$row['witness_order_id']
        ||!hash_equals($row['hmac'], bin2hex(brvtalNoticeHmac('recipient',
            [$scope['event'], $notice, $revision, $candidate['mailbox']], $key)))) {
        return ['suppressed', null, 'recipient_changed_or_ineligible'];
    }
    $mail=$scope['render'];
    $messageKey="event_notice:$notice:$revision:$buyer";
    $reference='event:'.$scope['event'];
    $outbox=brvtalNoticeRow($db, 'SELECT id FROM ticket_mail_outbox WHERE message_key=? FOR UPDATE', [$messageKey]);
    if (!$outbox&&!brvtal_public_abuse_mail_limit($candidate['mailbox'],
        brvtalNoticeFixtureQuota((string)$db->query('SELECT DATABASE()')->fetchColumn()))['allowed']) {
        return ['pending', null, 'rate_limited'];
    }
    $id=brvtal_ticket_mail_enqueue($db, $messageKey, $reference, $candidate['mailbox'], $mail['subject'], $mail['text'],
        $mail['html'], $mail['template_key'], $mail['template_version']);
    $stored=brvtalNoticeRow($db, 'SELECT related_ref,template_key,template_version,recipient_email,subject,body_text,
        body_html,state,attempts,provider_message_id,accepted_at
        FROM ticket_mail_outbox WHERE id=? FOR UPDATE', [$id]);
    if (!$stored||$stored['related_ref']!==$reference||$stored['template_key']!==$mail['template_key']
        ||(int)$stored['template_version']!==$mail['template_version']||$stored['body_html']!==$mail['html']
        ||$stored['recipient_email']!==$candidate['mailbox']||$stored['subject']!==$mail['subject']
        ||$stored['body_text']!==$mail['text']
        ||$stored['state']!=='queued'||(int)$stored['attempts']!==0
        ||$stored['provider_message_id']!==null||$stored['accepted_at']!==null) {
        throw new DomainException('NOTICE_OUTBOX_CONFLICT');
    }
    brvtal_mail_history_record($db, $id,
        ['event_id'=>$scope['event'], 'buyer_id'=>$buyer, 'template_key'=>$mail['template_key']]);
    $audit=brvtalNoticeRow($db, 'SELECT event_id,buyer_id,order_id,ticket_id,template_key,message_key,
        delivery_state,resend_email_id,recipient_digest
        FROM ticket_mail_history WHERE outbox_id=? FOR UPDATE', [$id]);
    $digest=hash_hmac('sha256', $candidate['mailbox'],
        brvtal_secret_value('BRVTAL_TICKET_MAIL_LOOKUP_SECRET')?:'test-fixture-only');
    if (!$audit||!is_string($audit['recipient_digest'])||!hash_equals($digest, $audit['recipient_digest'])
        ||(int)$audit['event_id']!==$scope['event']||(int)$audit['buyer_id']!==$buyer
        ||$audit['order_id']!==null||$audit['ticket_id']!==null||$audit['template_key']!==$mail['template_key']
        ||$audit['message_key']!==$messageKey||$audit['delivery_state']!=='queued'||$audit['resend_email_id']!==null) {
        throw new DomainException('NOTICE_HISTORY_CONFLICT');
    }
    return ['enqueued', $id, 'queued'];
}

/** Explicit bounded producer only. Locks + pending-state fence serialize duplicate callers.
 * No worker/cron, provider invocation, real recipients or production activation. */
function brvtalNoticeDispatch(PDO $db, int $notice, int $revision, int $limit=20): array
{
    if ($notice<1||$revision<1||$limit<1||$limit>20||$db->inTransaction())
        throw new InvalidArgumentException('NOTICE_DISPATCH_INVALID');
    $key=brvtalNoticeDispatchKey($db);
    if (brvtal_secret_value('BRVTAL_TICKET_MAIL_TESTING')!=='1'
        ||brvtal_secret_value('BRVTAL_TICKET_MAIL_MODE')!=='mock'
        ||brvtal_secret_value('BRVTAL_TICKET_MAIL_ALLOW_LIVE')==='1') {
        return ['state'=>'deferred', 'reason'=>'mail_disabled_or_not_fixture', 'results'=>[]];
    }
    $db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    $db->beginTransaction();
    try {
        $scope=brvtalNoticeDispatchSnapshot($db, $notice, $revision, $key);
        $results=[];
        foreach ($scope['rows'] as $row) {
            if ($row['intent_state']!=='pending'||count($results)>=$limit) {
                continue;
            }
            $db->exec('SAVEPOINT notice_recipient');
            try {
                [$state, $id, $reason]=brvtalNoticeDispatchIntent($db, $scope, $row, $notice, $revision, $key);
            } catch (PDOException $e) {
                // Deadlock/lock timeout/connection loss must roll back the whole batch.
                if ((int)($e->errorInfo[1]??0)!==1644 && (string)$e->getCode()!=='23000') {
                    throw $e;
                }
                $db->exec('ROLLBACK TO SAVEPOINT notice_recipient');
                [$state, $id, $reason]=['error', null, 'recipient_write_failed'];
            } catch (DomainException|InvalidArgumentException) {
                $db->exec('ROLLBACK TO SAVEPOINT notice_recipient');
                [$state, $id, $reason]=['error', null, 'recipient_conflict'];
            }
            if ($state!=='pending') {
                $update=$db->prepare("UPDATE ticket_event_notice_recipients SET intent_state=?,outbox_id=?
                    WHERE notice_id=? AND revision=? AND buyer_id=? AND intent_state='pending' AND outbox_id IS NULL");
                $update->execute([$state, $id, $notice, $revision, $row['buyer_id']]);
                if ($update->rowCount()!==1) {
                    throw new DomainException('NOTICE_FENCE_LOST');
                }
            }
            $results[]=['buyer_id'=>(int)$row['buyer_id'], 'state'=>$state, 'reason'=>$reason];
            $db->exec('RELEASE SAVEPOINT notice_recipient');
        }
        $db->commit();
        return ['state'=>'processed', 'results'=>$results];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/** A bounded synthetic-only producer stage; the existing mail stage owns transport. */
function brvtalNoticeWorker(PDO $db): string
{
    if (getenv('BRVTAL_EVENT_NOTICE_WORKER_ENABLED') !== '1') {
        return 'disabled';
    }
    brvtalNoticeDispatchKey($db);
    if (brvtal_secret_value('BRVTAL_TICKET_MAIL_TESTING') !== '1'
        || brvtal_secret_value('BRVTAL_TICKET_MAIL_MODE') !== 'mock'
        || brvtal_secret_value('BRVTAL_TICKET_MAIL_ALLOW_LIVE') === '1') {
        return 'not_ready';
    }
    // Five revisions, at most four recipients each: bounded independently of mail.
    $jobs = $db->query("SELECT r.notice_id,r.revision FROM ticket_event_notice_revisions r
        WHERE r.confirmed=1 AND r.cancelled_at_utc IS NULL
        AND EXISTS (SELECT 1 FROM ticket_event_notice_recipients i WHERE i.notice_id=r.notice_id
            AND i.revision=r.revision AND i.intent_state='pending')
        AND NOT EXISTS (SELECT 1 FROM ticket_event_notice_revisions newer
            WHERE newer.notice_id=r.notice_id AND newer.revision>r.revision)
        ORDER BY r.notice_id,r.revision LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    $state = 'idle';
    $rank = ['idle'=>0,'suppressed'=>1,'enqueued'=>2,'deferred'=>3,'failed'=>4,'unavailable'=>5];
    foreach ($jobs as $job) {
        try {
            $batch = brvtalNoticeDispatch($db, (int)$job['notice_id'], (int)$job['revision'], 4);
            $states = $batch['state'] === 'deferred' ? ['pending'] : array_column($batch['results'], 'state');
            foreach ($states as $intent) {
                $next = match ($intent) {
                    'pending'=>'deferred', 'error'=>'failed', 'enqueued'=>'enqueued', 'suppressed'=>'suppressed',
                    default=>'unavailable',
                };
                if ($rank[$next] > $rank[$state]) {
                    $state = $next;
                }
            }
        } catch (Throwable) {
            $state = 'unavailable';
        }
    }
    return $state;
}

/** Read-only event expediente: refund permission, not global mail history access. */
function brvtalNoticeProgress(PDO $db, int $event, int $revision, int $actor): array
{
    brvtalNoticeDispatchKey($db);
    if ($event < 1 || $revision < 1 || $db->inTransaction()) {
        throw new InvalidArgumentException('INVALID_FILTER');
    }
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->beginTransaction();
    try {
        $admin = brvtalNoticeRow($db, 'SELECT staff_role FROM admins WHERE id=? AND is_active=1', [$actor]);
        brvtalNoticeRequireFixture($db, (string)($admin['staff_role'] ?? ''));
        $r = brvtalNoticeRow(
            $db,
            'SELECT r.notice_id,r.audience_count,r.template_key,r.template_version_id
            FROM ticket_event_notice_revisions r JOIN ticket_event_notices n ON n.id=r.notice_id
            JOIN ticket_refund_event_decisions d ON d.event_id=n.event_id AND d.cause=n.cause
                AND d.declared_at_utc=n.decision_declared_at_utc
            JOIN mail_template_versions v ON v.id=r.template_version_id AND v.template_id=r.template_id
            WHERE r.event_id=? AND r.revision=? AND r.confirmed=1',
            [$event, $revision]
        );
        if (!$r || (int)$r['audience_count'] > BRVTAL_NOTICE_ORDER_LIMIT) {
            throw new DomainException('NOTICE_CONFLICT');
        }
        $q = $db->prepare("SELECT i.intent_state,o.id AS mail_id,o.state AS local_state,o.attempts,
            o.provider_message_id,o.accepted_at,h.id AS history_id,h.delivery_state,h.resend_email_id
            FROM ticket_event_notice_recipients i
            LEFT JOIN ticket_mail_outbox o ON o.id=i.outbox_id
                AND o.message_key=CONCAT('event_notice:',i.notice_id,':',i.revision,':',i.buyer_id)
                AND o.related_ref=CONCAT('event:',i.event_id) AND o.template_key=? AND o.template_version=?
            LEFT JOIN ticket_mail_history h ON h.outbox_id=o.id AND BINARY h.message_key=BINARY o.message_key
                AND h.event_id=i.event_id AND h.buyer_id=i.buyer_id AND h.order_id IS NULL AND h.ticket_id IS NULL
                AND h.template_key=o.template_key
            WHERE i.notice_id=? AND i.revision=? AND i.event_id=? ORDER BY i.buyer_id LIMIT 201");
        $q->execute([$r['template_key'], $r['template_version_id'], $r['notice_id'], $revision, $event]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== (int)$r['audience_count']) {
            throw new DomainException('NOTICE_CONFLICT');
        }
        $counts = array_fill_keys(['pending','suppressed','error','queued','retry','sending','uncertain',
            'failed','accepted','deferred','delivered','bounced','unknown'], 0);
        $recipients = [];
        $attempts = 0;
        foreach ($rows as $row) {
            $intent = $row['intent_state'];
            $local = 'none';
            $provider = 'none';
            $tries = 0;
            $state = $intent;
            if ($intent === 'enqueued') {
                $state = 'unknown';
                $local = 'unknown';
                $provider = 'unknown';
                if ($row['mail_id'] !== null && $row['history_id'] !== null
                    && in_array($row['local_state'],
                        ['queued','retry','sending','uncertain','failed','suppressed','accepted'], true)
                ) {
                    $tries = (int)$row['attempts'];
                    $local = $row['local_state'];
                    $receipt = $row['provider_message_id'];
                    if (is_string($receipt) && $receipt !== '' && $receipt === $row['resend_email_id']
                        && $row['accepted_at'] !== null
                        && in_array($row['delivery_state'],
                            ['accepted','deferred','delivered','bounced','failed'], true)
                    ) {
                        $provider = $row['delivery_state'];
                        $state = $provider;
                    } elseif ($receipt === null && $row['resend_email_id'] === null && $row['accepted_at'] === null
                        && in_array($row['delivery_state'], ['queued','suppressed'], true) && $local !== 'accepted') {
                        $provider = 'none';
                        $state = $local;
                    }
                }
            }
            ++$counts[$state];
            $attempts += $tries;
            // Ordinal within the immutable audience; no buyer ID, address, digest, receipt or content.
            $recipients[] = ['recipient'=>count($recipients)+1,'intent'=>$intent,'local'=>$local,
                'provider'=>$provider,'state'=>$state,'attempts'=>$tries];
        }
        return ['revision'=>$revision,'recipient_count'=>count($rows),'attempt_count'=>$attempts,
            'counts'=>$counts,'recipients'=>$recipients];
    } finally {
        $db->rollBack();
    }
}
