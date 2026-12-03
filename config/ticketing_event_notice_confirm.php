<?php
declare(strict_types=1);
require_once __DIR__.'/ticketing_event_notice_audience.php';
require_once __DIR__.'/mail_template_renderer.php';

const BRVTAL_NOTICE_POLICY = 'fixture-v1';
const BRVTAL_NOTICE_HMAC_VERSION = 1;

function brvtalNoticeCommand(array $raw): array
{
    $action=$raw['action']??null;
    $revision=$raw['revision']??null;
    $event=$raw['event_id']??null;
    $keys=$action==='draft'?['action','event_id','revision']:['action','event_id','revision','audience_hmac'];
    if (!in_array($action,['draft','confirm','cancel'],true) || count($raw)!==count($keys)
        || array_diff(array_keys($raw),$keys) || !is_int($event) || $event<1 || $event>4294967295
        || !is_int($revision) || $revision<($action==='draft'?0:1) || $revision>=4294967295
        || ($action!=='draft' && (!is_string($raw['audience_hmac']??null)
            || !preg_match('/^[a-f0-9]{64}$/D',$raw['audience_hmac'])))) throw new InvalidArgumentException('INVALID_COMMAND');
    return $raw;
}

function brvtalNoticeRow(PDO $db,string $sql,array $args): ?array
{
    $q=$db->prepare($sql); $q->execute($args);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

function brvtalNoticeHmac(string $domain,array $data,string $key): string
{
    return hash_hmac('sha256','brvtal:event-notice-'.$domain.':v1:'.json_encode($data,JSON_THROW_ON_ERROR),$key,true);
}

/** Bind the exact immutable publication and validated common output; later dispatch
 * must reconstruct from the pinned version, never latest, and reject any mismatch. */
function brvtalNoticePublication(PDO $db,array $event,array $incident,bool $readOnly=false): array
{
    $kind=$incident['cause']==='cancelled'?'event_cancelled':'event_postponed';
    $template=brvtalNoticeRow($db,"SELECT r.id AS template_id,v.id AS version_id,v.first_published_at,v.document_json
        FROM mail_template_registry r JOIN mail_template_versions v ON v.id=r.published_version_id AND v.template_id=r.id
        WHERE r.scope='ticketing' AND r.template_key=? AND v.first_published_at IS NOT NULL AND v.discarded_at IS NULL".($readOnly?'':' FOR UPDATE'),[$kind]);
    if (!$template) throw new DomainException('NOTICE_CONFLICT');
    // No mutable media references in this slice. Reject instead of pretending to freeze asset bytes.
    $document=json_decode($template['document_json'],true,64,JSON_THROW_ON_ERROR);
    brvtal_mail_template_validate($kind,'ticketing',$document);
    $title=(string)$event['title'];
    if (preg_match('~[\p{C}<>{}@]|(?:https?|javascript|data):|//|\b[0-9]{10,}\b~iu',$title)!==0)
        throw new DomainException('NOTICE_CONFLICT');
    $render=brvtal_mail_delivery_render($db,$kind,['event'=>$title,'link'=>'https://www.brvtal.com.co/buyer/']);
    if ($render['template_source']!=='published'||$render['template_version']!==(int)$template['version_id'])
        throw new DomainException('NOTICE_CONFLICT');
    return ['identity'=>[$kind,(int)$template['template_id'],(int)$template['version_id'],$template['first_published_at']],
        'render'=>$render];
}

/** One canonical audience commitment for both read-only editor and locked commands. */
function brvtalNoticeFreezeAudience(array $event,array $incident,int $notice,int $revision,string $role,string $key,
    array $publication,array $snapshot): array
{
    if ($snapshot['preview']['state']!=='known'||$snapshot['preview']['cause']!==$incident['cause'])
        throw new DomainException('NOTICE_CONFLICT');
    $rows=[];
    foreach ($snapshot['candidates'] as $candidate) {
        // Only synthetic recipients are permitted until #1671. No mailbox leaves this function.
        if (!preg_match('/@example\.(?:test|invalid)$/D',$candidate['mailbox'])) throw new DomainException('NOTICE_SANDBOX_ONLY');
        $rows[]=['buyer_id'=>$candidate['buyer_id'],'order_id'=>$candidate['witness_order_id'],
            'hmac'=>bin2hex(brvtalNoticeHmac('recipient',[(int)$event['id'],$notice,$revision,$candidate['mailbox']],$key))];
    }
    $identity=$publication['identity'];
    $render=$publication['render'];
    // Only authorized witnesses are committed, not transient excluded-group counts.
    // The future dispatcher can verify the commitment with persisted witnesses and pinned content.
    $hmac=brvtalNoticeHmac('audience',[$event,$incident,$notice,$revision,BRVTAL_NOTICE_POLICY,$role,$identity,
        hash('sha256',json_encode($render,JSON_THROW_ON_ERROR)),$rows],$key);
    return ['identity'=>$identity,'hmac'=>$hmac,'rows'=>$rows,'counts'=>$snapshot['preview']['counts'],
        'common'=>['subject'=>$render['subject'],'text'=>$render['text']]];
}

function brvtalNoticeFrozen(PDO $db,array $event,array $incident,int $notice,int $revision,string $role,string $key): array
{
    $publication=brvtalNoticePublication($db,$event,$incident);
    return brvtalNoticeFreezeAudience($event,$incident,$notice,$revision,$role,$key,$publication,
        brvtalNoticeSnapshot($db,(int)$event['id'],$role));
}

function brvtalNoticeMatches(array $prior,array $frozen): bool
{
    [, $template, $version, $published]=$frozen['identity'];
    return hash_equals($prior['audience_hmac'],$frozen['hmac'])
        && (int)$prior['audience_hmac_version']===BRVTAL_NOTICE_HMAC_VERSION
        && $prior['policy_version']===BRVTAL_NOTICE_POLICY && (int)$prior['template_id']===$template
        && (int)$prior['template_version_id']===$version && $prior['template_first_published_at_utc']===$published
        && (int)$prior['audience_count']===count($frozen['rows']);
}

/** Coherent editor read. This never creates a series, confirms, or returns recipient witnesses. */
function brvtalNoticeEditor(PDO $db,int $eventId,int $actor,int $epoch): array
{
    $key=brvtalNoticeDispatchKey($db);
    if ($eventId<1 || $db->inTransaction()) {
        throw new InvalidArgumentException('INVALID_FILTER');
    }
    $result=['state'=>'unknown','cause'=>null,'revision'=>null,'audience_state'=>'unknown','counts'=>null,
        'template_key'=>null,'template_version_id'=>null,'pinned_template_version_id'=>null,'common'=>null,
        'can_prepare'=>false,'can_confirm'=>false,'send_authorized'=>false];
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $db->beginTransaction();
    try {
        $admin=brvtalNoticeRow($db,'SELECT staff_role,is_active,credential_epoch FROM admins WHERE id=?',[$actor]);
        $role=(string)($admin['staff_role']??'');
        brvtalNoticeRequireFixture($db,$role);
        if ((int)($admin['is_active']??0)!==1 || $epoch<1 || $epoch!==(int)$admin['credential_epoch']) {
            throw new DomainException('FORBIDDEN');
        }
        $event=brvtalNoticeRow($db,'SELECT id,title,event_date,venue,venue_address,city,status,visibility,updated_at
            FROM events WHERE id=?',[$eventId]);
        $incident=brvtalNoticeRow($db,'SELECT cause,declared_at_utc,owner_admin_id
            FROM ticket_refund_event_decisions WHERE event_id=?',[$eventId]);
        if (!$event || !$incident || !in_array($incident['cause'],['cancelled','postponed'],true)) {
            return $result;
        }
        $result['cause']=$incident['cause'];
        $result['template_key']=$incident['cause']==='cancelled'?'event_cancelled':'event_postponed';
        $series=brvtalNoticeRow($db,'SELECT id,decision_declared_at_utc FROM ticket_event_notices WHERE event_id=? AND cause=?',
            [$eventId,$incident['cause']]);
        if ($series && $series['decision_declared_at_utc']!==$incident['declared_at_utc']) {
            return $result;
        }
        $notice=(int)($series['id']??0);
        $prior=$series?brvtalNoticeRow($db,'SELECT * FROM ticket_event_notice_revisions
            WHERE notice_id=? ORDER BY revision DESC LIMIT 1',[$notice]):null;
        if ($series && (!$prior || (int)$prior['revision']<1 || (int)$prior['event_id']!==$eventId
            || $prior['cause']!==$incident['cause'])) {
            return $result;
        }
        $revision=(int)($prior['revision']??0);
        $result['revision']=$revision;
        $result['state']=!$prior?'absent':($prior['cancelled_at_utc']!==null?'cancelled':
            ((int)$prior['confirmed']===1?'confirmed':'draft'));
        $result['pinned_template_version_id']=isset($prior['template_version_id'])?(int)$prior['template_version_id']:null;
        $snapshot=brvtalNoticeSnapshot($db,$eventId,$role);
        $result['audience_state']=$snapshot['preview']['state'];
        $result['counts']=$snapshot['preview']['counts'];
        try {
            $publication=brvtalNoticePublication($db,$event,$incident,true);
            $result['template_version_id']=$publication['identity'][2];
            $frozen=brvtalNoticeFreezeAudience($event,$incident,$notice,$revision,$role,$key,$publication,$snapshot);
        } catch (DomainException $error) {
            if ($error->getMessage()==='NOTICE_SANDBOX_ONLY') {
                throw $error;
            }
            return $result;
        } catch (InvalidArgumentException|JsonException|RuntimeException|TypeError) {
            return $result;
        }
        $result['can_prepare']=($prior===null || (int)$prior['confirmed']===0) && $revision<4294967294;
        if (in_array($result['state'],['absent','draft'],true)) {
            $result['common']=$frozen['common'];
        }
        if ($result['state']==='draft' && $revision<4294967295 && brvtalNoticeMatches($prior,$frozen)) {
            $result['can_confirm']=true;
            $result['audience_hmac']=bin2hex($frozen['hmac']);
        }
        return $result;
    } finally {
        $db->rollBack();
    }
}

function brvtalNoticeMutate(PDO $db,int $actor,int $epoch,array $raw): array
{
    $cmd=brvtalNoticeCommand($raw);
    $key=(string)getenv('BRVTAL_EVENT_NOTICE_FIXTURE_HMAC_KEY');
    if (getenv('BRVTAL_INTEGRATION_TESTS')!=='1'||getenv('BRVTAL_TEST_DB_HOST')!=='127.0.0.1'
        ||getenv('BRVTAL_EVENT_NOTICE_FIXTURE_POLICY')!==BRVTAL_NOTICE_POLICY||!preg_match('/^[a-f0-9]{64}$/D',$key)
        ||!preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D',(string)$db->query('SELECT DATABASE()')->fetchColumn()))
        throw new DomainException('NOTICE_SANDBOX_ONLY');
    if ($db->inTransaction()) throw new DomainException('NOTICE_CONFLICT');
    $db->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    $db->beginTransaction();
    try {
        $event=brvtalNoticeRow($db,'SELECT id,title,event_date,venue,venue_address,city,status,visibility,updated_at
            FROM events WHERE id=? FOR UPDATE',[$cmd['event_id']]);
        $admin=brvtalNoticeRow($db,'SELECT staff_role,is_active,credential_epoch FROM admins WHERE id=? FOR UPDATE',[$actor]);
        $role=(string)($admin['staff_role']??'');
        brvtalNoticeRequireFixture($db,$role);
        if ((int)($admin['is_active']??0)!==1||$epoch<1||$epoch!==(int)$admin['credential_epoch']) throw new DomainException('FORBIDDEN');
        $incident=brvtalNoticeRow($db,'SELECT cause,declared_at_utc,owner_admin_id FROM ticket_refund_event_decisions WHERE event_id=? FOR UPDATE',[$cmd['event_id']]);
        if (!$event||!$incident||!in_array($incident['cause'],['cancelled','postponed'],true)) throw new DomainException('NOTICE_CONFLICT');
        $series=brvtalNoticeRow($db,'SELECT id,decision_declared_at_utc FROM ticket_event_notices WHERE event_id=? AND cause=? FOR UPDATE',
            [$cmd['event_id'],$incident['cause']]);
        if (!$series) {
            if ($cmd['action']!=='draft'||$cmd['revision']!==0) throw new DomainException('NOTICE_CONFLICT');
            $db->prepare('INSERT INTO ticket_event_notices(event_id,cause,decision_declared_at_utc) VALUES (?,?,?)')
                ->execute([$cmd['event_id'],$incident['cause'],$incident['declared_at_utc']]);
            $series=['id'=>$db->lastInsertId(),'decision_declared_at_utc'=>$incident['declared_at_utc']];
        }
        if ($series['decision_declared_at_utc']!==$incident['declared_at_utc']) throw new DomainException('NOTICE_CONFLICT');
        $notice=(int)$series['id'];
        $prior=brvtalNoticeRow($db,'SELECT * FROM ticket_event_notice_revisions WHERE notice_id=? ORDER BY revision DESC LIMIT 1 FOR UPDATE',[$notice]);
        $revision=(int)($prior['revision']??0);
        if ($cmd['revision']!==$revision||($cmd['action']!=='draft'&&(!$prior||!hash_equals(bin2hex($prior['audience_hmac']),$cmd['audience_hmac']))))
            throw new DomainException('NOTICE_CONFLICT');
        if ($cmd['action']==='cancel') {
            if ((int)$prior['confirmed']===1) throw new DomainException('NOTICE_CONFLICT');
            $db->prepare('UPDATE ticket_event_notice_revisions SET cancelled_by_admin_id=?,cancelled_at_utc=UTC_TIMESTAMP(6)
                WHERE notice_id=? AND revision=? AND cancelled_at_utc IS NULL')->execute([$actor,$notice,$revision]);
            $db->commit(); return ['revision'=>$revision,'state'=>'cancelled','send_authorized'=>false];
        }
        if ($cmd['action']==='draft') {
            if ((int)($prior['confirmed']??0)===1) throw new DomainException('NOTICE_CONFLICT');
            ++$revision;
        } elseif ($prior['cancelled_at_utc']!==null) throw new DomainException('NOTICE_CONFLICT');
        try {$frozen=brvtalNoticeFrozen($db,$event,$incident,$notice,$revision,$role,hex2bin($key));}
        catch (InvalidArgumentException|JsonException|TypeError) {throw new DomainException('NOTICE_CONFLICT');}
        [$kind,$template,$version,$published]=$frozen['identity'];
        $count=count($frozen['rows']);
        if ($cmd['action']==='draft') {
            $db->prepare('INSERT INTO ticket_event_notice_revisions(notice_id,revision,event_id,cause,created_by_admin_id,template_key,
                template_id,template_version_id,template_first_published_at_utc,audience_hmac,audience_hmac_version,audience_count,policy_version)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$notice,$revision,$cmd['event_id'],$incident['cause'],$actor,
                $kind,$template,$version,$published,$frozen['hmac'],BRVTAL_NOTICE_HMAC_VERSION,$count,BRVTAL_NOTICE_POLICY]);
        } else {
            if (!brvtalNoticeMatches($prior,$frozen)) throw new DomainException('NOTICE_CONFLICT');
            if ((int)$prior['confirmed']===0) {
                $db->prepare('UPDATE ticket_event_notice_revisions SET confirmed=1,confirmed_by_admin_id=?,confirmed_at_utc=UTC_TIMESTAMP(6)
                    WHERE notice_id=? AND revision=? AND confirmed=0')->execute([$actor,$notice,$revision]);
                $insert=$db->prepare('INSERT INTO ticket_event_notice_recipients(notice_id,revision,event_id,buyer_id,witness_order_id,recipient_hmac)
                    VALUES(?,?,?,?,?,?)');
                foreach ($frozen['rows'] as $row) $insert->execute([$notice,$revision,$cmd['event_id'],$row['buyer_id'],$row['order_id'],hex2bin($row['hmac'])]);
            } else {
                $q=$db->prepare('SELECT buyer_id,witness_order_id,LOWER(HEX(recipient_hmac)) AS digest FROM ticket_event_notice_recipients
                    WHERE notice_id=? AND revision=? ORDER BY buyer_id FOR UPDATE');
                $q->execute([$notice,$revision]);
                $stored=array_map(static fn(array $r)=>[(int)$r['buyer_id'],(int)$r['witness_order_id'],$r['digest']],$q->fetchAll(PDO::FETCH_ASSOC));
                $expected=array_map(static fn(array $r)=>[$r['buyer_id'],$r['order_id'],$r['hmac']],$frozen['rows']);
                if ($stored!==$expected) throw new DomainException('NOTICE_CONFLICT');
            }
        }
        $db->commit();
        return ['revision'=>$revision,'state'=>$cmd['action']==='draft'?'draft':'confirmed','audience_hmac'=>bin2hex($frozen['hmac']),
            'template_version_id'=>$version,'counts'=>$frozen['counts'],'common'=>$frozen['common'],'send_authorized'=>false];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
