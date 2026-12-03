<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/admin_activity.php';
require_once __DIR__ . '/../config/indexnow.php';
require_once __DIR__ . '/event-workflow-lib.php';

function brvtal_event_workflow_reject_composite_fields(array $input): void
{
    $event = $input['event'] ?? null;
    if (is_array($event)) {
        foreach ([
            'id','title','slug','event_date','venue','venue_address','city','description','skin','accent','cover_image',
            'ticket_url','ticket_instructions','ticket_qr','featured','archive_year','status','sort_order',
            'seo_title','seo_description','visibility',
        ] as $field) {
            if (array_key_exists($field, $event) && (is_array($event[$field]) || is_object($event[$field]))) {
                throw new InvalidArgumentException('INVALID_FIELD_TYPE');
            }
        }
    }
    if (is_array($input['ticket_types'] ?? null)) {
        foreach ($input['ticket_types'] as $ticket) {
            if (!is_array($ticket)) continue;
            foreach ([
                'id','name','description','price','currency','external_url','payment_instructions','qr_image',
                'status','available_from','available_until','sort_order',
            ] as $field) {
                if (array_key_exists($field, $ticket) && (is_array($ticket[$field]) || is_object($ticket[$field]))) {
                    throw new InvalidArgumentException('INVALID_FIELD_TYPE');
                }
            }
        }
    }
    if (is_array($input['lineup'] ?? null)) {
        foreach ($input['lineup'] as $item) {
            if (!is_array($item)) continue;
            foreach (['artist_id','lineup_order','role'] as $field) {
                if (array_key_exists($field, $item) && (is_array($item[$field]) || is_object($item[$field]))) {
                    throw new InvalidArgumentException('INVALID_FIELD_TYPE');
                }
            }
        }
    }
    if (is_array($input['timetable'] ?? null)) {
        foreach ($input['timetable'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach (['id','artist_id','label','starts_at','ends_at','timezone','status','sort_order'] as $field) {
                if (array_key_exists($field, $item) && (is_array($item[$field]) || is_object($item[$field]))) {
                    throw new InvalidArgumentException('INVALID_FIELD_TYPE');
                }
            }
        }
    }
}

/**
 * Isolated configuration operation: never participates in the composite event save.
 * The existing editor session and Forms owner permission are both required.
 */
function brvtal_event_workflow_rsvp(PDO $pdo, array $config, string $method): never
{
    require_once __DIR__ . '/../config/form_definition_store.php';
    require_once __DIR__ . '/../config/form_entries.php';
    try {
        brvtalFormDefinitionRequire($pdo, (int)($_SESSION['admin_id'] ?? 0));
        if (!brvtalFormsRsvpFixture($pdo, $config) || !brvtalFormsCaptureEnabled($config)) {
            json_response(['ok'=>false,'error'=>'FORM_CAPTURE_UNAVAILABLE'],403);
        }
        if ($method === 'GET') {
            $rawId = $_GET['id'] ?? null;
            if (count($_GET) !== 2 || !is_string($rawId)
                || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $rawId) || (int)$rawId > 4294967295) {
                throw new InvalidArgumentException('INVALID_EVENT_ID');
            }
            $eventId = (int)$rawId;
            if (brvtal_event_workflow_fetch_event($pdo, $eventId) === null) {
                json_response(['ok'=>false,'error'=>'EVENT_NOT_FOUND'],404);
            }
            json_response(['ok'=>true,'data'=>brvtalFormsRsvpConfiguration($pdo, $config, $eventId)]);
        }
        brvtal_admin_require_csrf();
        if (count($_GET) !== 1) throw new InvalidArgumentException('FORM_PAYLOAD_INVALID');
        if (!preg_match('~^application/json(?:\s*;|\s*$)~i', (string)($_SERVER['CONTENT_TYPE'] ?? ''))) {
            json_response(['ok'=>false,'error'=>'INVALID_CONTENT_TYPE'],415);
        }
        $raw = file_get_contents('php://input', false, null, 0, 4097);
        if (!is_string($raw) || strlen($raw) > 4096) {
            json_response(['ok'=>false,'error'=>'PAYLOAD_TOO_LARGE'],413);
        }
        $input = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        $fields = ['action','event_id','public_id','version','capacity'];
        if (!is_array($input) || count($input) !== count($fields) || array_diff($fields,array_keys($input))) {
            throw new InvalidArgumentException('FORM_PAYLOAD_INVALID');
        }
        $positive = static fn(mixed $value): bool => is_int($value) && $value >= 1 && $value <= 4294967295;
        if (!in_array($input['action'], ['configure','unlink'], true)
            || !$positive($input['event_id'])
            || !is_string($input['public_id']) || !preg_match('/\A[a-f0-9]{32}\z/D', $input['public_id'])
            || ($input['action'] === 'configure' && (!$positive($input['version'])
                || ($input['capacity'] !== null && !$positive($input['capacity']))))
            || ($input['action'] === 'unlink' && ($input['version'] !== null || $input['capacity'] !== null))) {
            throw new InvalidArgumentException('FORM_PAYLOAD_INVALID');
        }
        // The validated object is flat. Reject duplicate keys rather than last-key-wins.
        if (preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"\s*:~s', $raw) !== count($fields)) {
            throw new InvalidArgumentException('FORM_PAYLOAD_INVALID');
        }
        brvtalFormsRsvpConfigure($pdo, $config, $input['event_id'], $input['public_id'], $input['version'], $input['capacity']);
        // Return the outcome of this transaction; subsequent GET is a fresh read.
        json_response(['ok'=>true]);
    } catch (InvalidArgumentException | JsonException) {
        json_response(['ok'=>false,'error'=>'FORM_PAYLOAD_INVALID'],422);
    } catch (DomainException $e) {
        $code = $e->getMessage();
        $status = $code === 'FORBIDDEN' ? 403 : 409;
        json_response(['ok'=>false,'error'=>in_array($code,['FORBIDDEN','FORM_VERSION_CONFLICT','FORM_RSVP_FULL'],true)
            ? $code : 'FORM_INTENT_CONFLICT'],$status);
    } catch (Throwable) {
        json_response(['ok'=>false,'error'=>'FORM_CAPTURE_UNAVAILABLE'],503);
    }
}

brvtal_admin_require();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET','POST'], true)) {
    json_response(['ok'=>false,'error'=>'METHOD_NOT_ALLOWED'], 405, ['Allow'=>'GET, POST']);
}

try {
    $pdo = db();
    if (array_key_exists('operation', $_GET)) {
        if ($_GET['operation'] !== 'rsvp') json_response(['ok'=>false,'error'=>'INVALID_OPERATION'],422);
        brvtal_event_workflow_rsvp($pdo, $GLOBALS['config'], $method);
    }
    if ($method === 'GET') {
        $eventId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($eventId === false) {
            throw new InvalidArgumentException('INVALID_EVENT_ID');
        }
        $event = brvtal_event_workflow_fetch_event($pdo, (int)$eventId, false);
        if ($event === null) {
            throw new RuntimeException('EVENT_NOT_FOUND');
        }
        json_response([
            'ok'=>true,
            'data'=>[
                'event'=>$event,
                'ticket_types'=>brvtal_event_workflow_fetch_tickets($pdo, (int)$eventId, false),
                'lineup'=>brvtal_event_workflow_fetch_lineup($pdo, (int)$eventId, false),
                'timetable'=>brvtalEventTimetableForEditor(
                    brvtalEventWorkflowFetchTimetable($pdo, (int)$eventId, false)
                ),
            ],
        ]);
    }

    brvtal_admin_require_csrf();
    $input = input_json();
    brvtal_event_workflow_reject_composite_fields($input);
    $request = brvtal_event_workflow_request($input);
    $indexNowBefore = $request['event_id'] !== null
        ? brvtal_event_workflow_fetch_event($pdo, (int)$request['event_id'], false)
        : null;
    $rawEvent = is_array($input['event'] ?? null) ? $input['event'] : [];
    foreach (['seo_title'=>190,'seo_description'=>320] as $field=>$max) {
        if (!array_key_exists($field, $rawEvent)) continue;
        $request['event'][$field] = brvtal_event_workflow_text($rawEvent[$field], $max);
    }
    $result = brvtal_event_workflow_apply(
        $pdo,
        $request,
        static function (
            string $action,
            string $resource,
            int $id,
            ?array $before,
            ?array $after,
            array $meta,
            ?string $label
        ) use ($pdo): void {
            brvtal_activity_record($pdo, $action, $resource, $id, $before, $after, $meta, $label);
        }
    );
    brvtalIndexNowNotifyChange($pdo, 'events', $indexNowBefore, $result['event']);
    brvtal_log('ADMIN_EVENT_WORKFLOW', 'Event workflow saved atomically', [
        'event_id'=>(int)$result['event']['id'],
        'ticket_count'=>count($result['ticket_types']),
        'lineup_count'=>count($result['lineup']),
        'timetable_count'=>count($result['timetable']),
    ]);
    json_response(['ok'=>true,'data'=>$result]);
} catch (InvalidArgumentException $e) {
    json_response(['ok'=>false,'error'=>$e->getMessage()], 422);
} catch (RuntimeException $e) {
    if ($e->getMessage() === 'EVENT_NOT_FOUND') {
        json_response(['ok'=>false,'error'=>'EVENT_NOT_FOUND'], 404);
    }
    if ($e->getMessage() === 'ACTIVITY_SCHEMA_MISSING') {
        json_response(['ok'=>false,'error'=>'ACTIVITY_SCHEMA_MISSING'], 503);
    }
    brvtal_log('API_ERROR', 'Event workflow failed', ['message'=>$e->getMessage()]);
    json_response(['ok'=>false,'error'=>'EVENT_WORKFLOW_FAILED'], 500);
} catch (PDOException $e) {
    $code = (int)($e->errorInfo[1] ?? 0);
    brvtal_log('DB_ERROR', 'Event workflow database failure', ['code'=>$code,'message'=>$e->getMessage()]);
    if ($code === 1062) json_response(['ok'=>false,'error'=>'DUPLICATE_SLUG'], 409);
    json_response(['ok'=>false,'error'=>'DATABASE_ERROR'], 500);
} catch (Throwable $e) {
    brvtal_log('API_ERROR', 'Event workflow failed', ['class'=>$e::class,'message'=>$e->getMessage()]);
    json_response(['ok'=>false,'error'=>'EVENT_WORKFLOW_FAILED'], 500);
}
