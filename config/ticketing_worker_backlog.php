<?php
declare(strict_types=1);

/**
 * Persisted queue evidence only; this is not a worker heartbeat or a health check.
 * Counts of failure/uncertainty are orthogonal to scheduling counts.
 */
function brvtalWorkerBacklogUnknown(): array
{
    return [
        'state' => 'unknown',
        'eligible' => null,
        'future' => null,
        'failed' => null,
        'uncertain' => null,
        'suppressed' => null,
        'processing' => null,
        'lease_blocked' => null,
        'reconcile_due' => null,
        'oldest_eligible_age_seconds' => null,
    ];
}

/**
 * One aggregate per queue, using a caller-supplied UTC clock.
 * Only fixed SQL and counts cross the persistence boundary; no job payloads.
 */
function brvtalWorkerBacklogAggregate(PDO $db, string $sql, string $clock): array
{
    try {
        $stmt = $db->prepare($sql);
        $stmt->execute([$clock]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        return brvtalWorkerBacklogUnknown();
    }
    if (!is_array($row) || (int)$row['invalid_rows'] !== 0
        || (int)$row['total_rows'] > 100000) {
        return brvtalWorkerBacklogUnknown();
    }
    $result = brvtalWorkerBacklogUnknown();
    $result['state'] = 'known';
    foreach (['eligible', 'future', 'failed', 'uncertain', 'suppressed',
        'processing', 'lease_blocked', 'reconcile_due'] as $key) {
        $result[$key] = $row[$key] === null ? null : (int)$row[$key];
    }
    $age = $row['oldest_eligible_age_seconds'];
    if ($result['eligible'] > 0 && ($age === null || (int)$age < 0)) {
        return brvtalWorkerBacklogUnknown();
    }
    $result['oldest_eligible_age_seconds'] = $age === null ? null : (int)$age;
    return $result;
}

/** Same due-time and effective ordering as brvtal_ticket_issue_process_next.
 * Issuance deliberately has no attempt cap and no persisted lease.
 */
function brvtalWorkerBacklogIssue(PDO $db, DateTimeImmutable $utc): array
{
    return brvtalWorkerBacklogAggregate(
        $db,
        "
        SELECT COUNT(*) AS total_rows,
            COUNT(CASE WHEN state IS NULL OR state NOT IN ('pending','failed','processing','done')
                OR attempts IS NULL OR attempts < 0
                OR created_at_utc IS NULL OR created_at_utc > clock
                OR YEAR(created_at_utc)=0
                OR (next_attempt_at_utc IS NOT NULL AND YEAR(next_attempt_at_utc)=0)
                THEN 1 END) AS invalid_rows,
            COUNT(CASE WHEN state IN ('pending','failed')
                AND (next_attempt_at_utc IS NULL OR next_attempt_at_utc <= clock) THEN 1 END) AS eligible,
            COUNT(CASE WHEN state IN ('pending','failed') AND next_attempt_at_utc > clock THEN 1 END) AS future,
            COUNT(CASE WHEN state='failed' THEN 1 END) AS failed,
            NULL AS uncertain, NULL AS suppressed,
            COUNT(CASE WHEN state='processing' THEN 1 END) AS processing,
            NULL AS lease_blocked, NULL AS reconcile_due,
            TIMESTAMPDIFF(SECOND, MIN(CASE WHEN state IN ('pending','failed')
                AND (next_attempt_at_utc IS NULL OR next_attempt_at_utc <= clock)
                THEN COALESCE(next_attempt_at_utc, created_at_utc) END), MAX(clock))
                AS oldest_eligible_age_seconds
        FROM (SELECT state, attempts, created_at_utc, next_attempt_at_utc
            FROM ticket_issue_outbox LIMIT 100001) AS jobs
        CROSS JOIN (SELECT CAST(? AS DATETIME(6)) AS clock) AS snapshot
        ",
        $utc->format('Y-m-d H:i:s.u')
    );
}

/** Same strict lease/window bounds as mail claim and stale reconciliation.
 * A sending row is never eligible for replay merely because its lease expired.
 */
function brvtalWorkerBacklogMail(PDO $db, DateTimeImmutable $utc): array
{
    $claimable = "state IN ('queued','retry') AND attempts < 5
        AND (locked_until IS NULL OR locked_until < clock)
        AND (first_attempt_at IS NULL OR first_attempt_at > DATE_SUB(clock, INTERVAL 23 HOUR))";
    $stale = "state IN ('queued','retry','sending') AND provider_message_id IS NULL AND accepted_at IS NULL
        AND (locked_until IS NULL OR locked_until < clock)
        AND ((state='sending' AND locked_until IS NOT NULL AND locked_until < clock)
            OR (state IN ('queued','retry') AND
                (attempts >= 5 OR first_attempt_at <= DATE_SUB(clock, INTERVAL 23 HOUR))))";
    return brvtalWorkerBacklogAggregate(
        $db,
        "
        SELECT COUNT(*) AS total_rows,
            COUNT(CASE WHEN state IS NULL OR state NOT IN
                ('queued','retry','sending','accepted','failed','uncertain','suppressed')
                OR attempts IS NULL OR attempts < 0
                OR created_at IS NULL OR created_at > clock OR YEAR(created_at)=0
                OR next_attempt_at IS NULL OR YEAR(next_attempt_at)=0
                OR (first_attempt_at IS NOT NULL AND
                    (YEAR(first_attempt_at)=0 OR first_attempt_at > clock))
                OR (locked_until IS NOT NULL AND YEAR(locked_until)=0)
                THEN 1 END) AS invalid_rows,
            COUNT(CASE WHEN {$claimable} AND next_attempt_at <= clock THEN 1 END) AS eligible,
            COUNT(CASE WHEN {$claimable} AND next_attempt_at > clock THEN 1 END) AS future,
            COUNT(CASE WHEN state='failed' THEN 1 END) AS failed,
            COUNT(CASE WHEN state='uncertain' THEN 1 END) AS uncertain,
            COUNT(CASE WHEN state='suppressed' THEN 1 END) AS suppressed,
            COUNT(CASE WHEN state='sending' THEN 1 END) AS processing,
            COUNT(CASE WHEN state IN ('queued','retry','sending') AND locked_until >= clock
                THEN 1 END) AS lease_blocked,
            COUNT(CASE WHEN {$stale} THEN 1 END) AS reconcile_due,
            TIMESTAMPDIFF(SECOND, MIN(CASE WHEN {$claimable} AND next_attempt_at <= clock
                THEN next_attempt_at END), MAX(clock)) AS oldest_eligible_age_seconds
        FROM (SELECT state, attempts, created_at, next_attempt_at, first_attempt_at,
                locked_until, provider_message_id, accepted_at
            FROM ticket_mail_outbox LIMIT 100001) AS jobs
        CROSS JOIN (SELECT CAST(? AS DATETIME) AS clock) AS snapshot
        ",
        $utc->format('Y-m-d H:i:s')
    );
}

/**
 * Read-only repeatable-read snapshot of both local queues. A verified empty queue
 * has eligible=0 and age=null; unknown evidence never becomes zero. For issuance,
 * mail-only counters are null (not applicable). Over the 100000-row budget each
 * queue independently returns unknown, never a partial count presented as exact.
 */
function brvtalWorkerBacklog(PDO $db, DateTimeImmutable $clock): array
{
    $utc = $clock->setTimezone(new DateTimeZone('UTC'));
    if ($db->inTransaction()) {
        throw new InvalidArgumentException('BACKLOG_TRANSACTION_ACTIVE');
    }
    $unknown = ['issue' => brvtalWorkerBacklogUnknown(), 'mail' => brvtalWorkerBacklogUnknown()];
    try {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $db->beginTransaction();
        $result = [
            'issue' => brvtalWorkerBacklogIssue($db, $utc),
            'mail' => brvtalWorkerBacklogMail($db, $utc),
        ];
        $db->commit();
        return $result;
    } catch (PDOException) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return $unknown;
    }
}
