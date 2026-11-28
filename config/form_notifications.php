<?php
declare(strict_types=1);

require_once __DIR__ . '/form_entries.php';
require_once __DIR__ . '/ticketing_mail_outbox.php';

/** Routing is server-owned, never derived from submitted fields or headers. */
function brvtalFormsNotificationRecipient(array $config): string
{
    $recipient = $config['forms']['notifications']['recipient'] ?? 'contacto@brvtal.com.co';
    if (!is_string($recipient) || strlen($recipient) > 254
        || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
        throw new DomainException('FORM_NOTIFICATION_RECIPIENT_INVALID');
    }
    $recipient = strtolower($recipient);
    $domain = substr(strrchr($recipient, '@'), 1);
    $testing = brvtal_secret_value('BRVTAL_TICKET_MAIL_TESTING') === '1';
    if ($domain !== 'brvtal.com.co' && !($testing && $domain === 'brvtal.invalid')) {
        throw new DomainException('FORM_NOTIFICATION_RECIPIENT_INVALID');
    }
    return $recipient;
}

function brvtalFormsNotificationTransportReady(string $recipient): bool
{
    $mode = brvtal_secret_value('BRVTAL_TICKET_MAIL_MODE');
    if ($mode === 'mock') return brvtal_secret_value('BRVTAL_TICKET_MAIL_TESTING') === '1';
    if (!brvtal_mail_history_allowed()) return false;
    if ($mode === 'test') return brvtal_ticket_test_recipient_allowed($recipient);
    return $mode === 'live'
        && brvtal_secret_value('BRVTAL_TICKET_MAIL_ALLOW_LIVE') === '1'
        && brvtal_secret_value('BRVTAL_TICKET_MAIL_DNS_VERIFIED') === '1'
        && brvtal_secret_value('BRVTAL_TICKET_MAIL_PRIVACY_APPROVED') === '1';
}

/** Process one pending intent atomically. Lock the entry before its intent,
 * matching retention/redaction order. No external transport inside this transaction.
 */
function brvtalFormsNotificationEnqueue(PDO $pdo, string $entryId, string $action, string $recipient): string
{
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT form_key,version_number,definition_sha256,state,
            retention_until_utc<=UTC_TIMESTAMP(6) AS expired FROM form_entries WHERE entry_id=? FOR UPDATE');
        $q->execute([$entryId]);
        $entry = $q->fetch(PDO::FETCH_ASSOC);
        $q = $pdo->prepare('SELECT state FROM form_notification_intents WHERE entry_id=? AND action_key=? FOR UPDATE');
        $q->execute([$entryId,$action]);
        if (!$entry || $q->fetchColumn() !== 'pending') {
            $pdo->commit();
            return 'skipped';
        }
        if (($entry['form_key'] === 'contact' && $action !== 'contact_notify_bridge')
            || ($entry['form_key'] !== 'contact' && $action !== 'form_entry_received')) {
            throw new DomainException('FORM_NOTIFICATION_SCOPE_INVALID');
        }
        $state = 'suppressed';
        if ($entry['state'] !== 'redacted' && !(int)$entry['expired']) {
            $name = 'Contacto';
            if ($entry['form_key'] !== 'contact') {
                $q = $pdo->prepare('SELECT privacy_policy_json,delivery_policy_json FROM form_publication_policies
                    WHERE form_key=? AND version_number=? AND definition_sha256=?');
                $q->execute([$entry['form_key'],$entry['version_number'],$entry['definition_sha256']]);
                $policy = $q->fetch(PDO::FETCH_ASSOC);
                if (!$policy || json_decode($policy['delivery_policy_json'],true,16,JSON_THROW_ON_ERROR)
                    !== ['actions'=>['form_entry_received']]) throw new DomainException('FORM_NOTIFICATION_SCOPE_INVALID');
                $name = json_decode($policy['privacy_policy_json'],true,16,JSON_THROW_ON_ERROR)['form_title'] ?? null;
            }
            $reference = bin2hex($entryId);
            $key = 'forms:'.$reference.':'.$action.':'.hash('sha256',$recipient);
            $relation = 'form:'.$entry['form_key'].':'.$reference;
            $kind = 'form_entry_received';
            $fixture = brvtal_secret_value('BRVTAL_TICKET_MAIL_TESTING') === '1'
                && getenv('BRVTAL_TICKET_MAIL_TESTING') === '1';
            $link = ($fixture ? 'https://brvtal.invalid' : 'https://www.brvtal.com.co').'/discadmin/?module=forms';
            $snapshot = brvtal_mail_delivery_render($pdo,$kind,[
                'form_key'=>$entry['form_key'],'form_name'=>$name,'entry_reference'=>$reference,'link'=>$link,
            ],'forms');
            $id = brvtal_ticket_mail_enqueue($pdo,$key,$relation,$recipient,$snapshot['subject'],
                $snapshot['text'],$snapshot['html'],$kind,$snapshot['template_version']);
            // No legacy text-only fallback: preserve the exact rendered snapshot.
            $q = $pdo->prepare('SELECT body_html FROM ticket_mail_outbox WHERE id=?');
            $q->execute([$id]);
            if ($q->fetchColumn() !== $snapshot['html']) throw new RuntimeException('FORM_NOTIFICATION_SNAPSHOT_MISSING');
            // The intent and outbox/history share one transaction. The explicit
            // relation lives in related_ref + message_key, not invented ticket IDs.
            brvtal_mail_history_record($pdo,$id,['template_key'=>$kind]);
            $state = 'enqueued';
        }
        $q = $pdo->prepare("UPDATE form_notification_intents SET state=? WHERE entry_id=? AND action_key=? AND state='pending'");
        $q->execute([$state,$entryId,$action]);
        if ($q->rowCount() !== 1) throw new RuntimeException('FORM_NOTIFICATION_CONFLICT');
        $pdo->commit();
        return $state;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Bounded producer batch, independent from the fenced delivery worker (#2076).
 * Legacy contact_notify intents never enter this query, including after retries.
 * Failure leaves the durable entry and intent untouched for a later authorized run.
 */
function brvtalFormsNotificationsProcess(PDO $pdo, array $config, int $limit = 25): array
{
    if ($limit < 1 || $limit > 100 || $pdo->inTransaction()) {
        throw new InvalidArgumentException('FORM_NOTIFICATION_BATCH_INVALID');
    }
    $result = ['enqueued'=>0,'suppressed'=>0,'skipped'=>0,'failed'=>0];
    if (!brvtalFormsNotificationsEnabled($config)) return $result;
    $recipient = brvtalFormsNotificationRecipient($config);
    if (!brvtalFormsNotificationTransportReady($recipient)) return $result;
    $rows = $pdo->query("SELECT entry_id,action_key FROM form_notification_intents
        WHERE state='pending' AND action_key IN ('contact_notify_bridge','form_entry_received')
        ORDER BY created_at_utc,entry_id,action_key LIMIT ".$limit)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        try {
            $state = brvtalFormsNotificationEnqueue($pdo,$row['entry_id'],$row['action_key'],$recipient);
            ++$result[$state];
        } catch (Throwable) {
            ++$result['failed'];
        }
    }
    return $result;
}
