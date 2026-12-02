<?php
declare(strict_types=1);
require_once __DIR__ . '/../../config/bootstrap.php';
require_once __DIR__ . '/../../config/buyer_auth.php';
require_once __DIR__ . '/../../config/buyer_account.php';
require_once __DIR__ . '/../../config/ticketing_recovery.php';

header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; frame-ancestors \'none\'');
$method=strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method,['GET','POST'],true)) {
    json_response(['ok'=>false,'error'=>'METHOD_NOT_ALLOWED'],405,['Allow'=>'GET, POST']);
}
try {
    brvtalBuyerSessionStart();
    $buyer=(int)($_SESSION['buyer_id'] ?? 0);
    if ($buyer<1) json_response(['ok'=>false,'error'=>'AUTH_REQUIRED'],401);
    $db=db();
    if (!brvtalBuyerAccountAuthorized($db,$buyer)) {
        json_response(['ok'=>false,'error'=>'AUTH_REQUIRED'],401);
    }
    if ($method==='GET') {
        if ($_GET === ['recovery_preferences'=>'1']) {
            $preferences=brvtalRecoveryBuyerPreferences($db,$buyer);
            if ($preferences === null) json_response(['ok'=>false,'error'=>'PREFERENCE_UNAVAILABLE'],404);
            json_response(['ok'=>true,'data'=>$preferences]);
        }
        if (array_key_exists('recovery_policy', $_GET)) {
            $event=$_GET['event_id'] ?? null;
            if ($_GET['recovery_policy'] !== '1' || array_diff(array_keys($_GET),['recovery_policy','event_id'])
                || !is_string($event) || !preg_match('/^[1-9][0-9]{0,9}$/D',$event)
                || (int)$event > 4294967295) {
                json_response(['ok'=>false,'error'=>'INVALID_REQUEST'],422);
            }
            if (!brvtalRecoveryBuyerAllowed($db,$buyer)) {
                json_response(['ok'=>false,'error'=>'PREFERENCE_UNAVAILABLE'],404);
            }
            $active=BrvtalRecoveryConsentFixture::read($db,$buyer,(int)$event);
            // Policy reads do not grant consent or guarantee event eligibility.
            $fence=$active === null ? BrvtalRecoveryConsentFixture::inactiveGeneration($db,$buyer,(int)$event) : null;
            json_response(['ok'=>true,'data'=>[
                'event_id'=>(int)$event,'purpose'=>'recovery_reminders','synthetic'=>true,
                'policy'=>BrvtalRecoveryConsentFixture::policy(),
                'active'=>$active !== null,'after_generation'=>$fence,
            ]]);
        }
        $filters=brvtalBuyerAccountFilters($_GET);
        $data=brvtalBuyerAccountOrders($db,$buyer,$filters);
        if (brvtalRecoveryBuyerAllowed($db,$buyer)) $data['recovery_preferences_available']=true;
        json_response(['ok'=>true,'data'=>$data]);
    }
    if (!brvtalBuyerCsrfValid($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        json_response(['ok'=>false,'error'=>'CSRF_INVALID'],403);
    }
    $body=input_json();
    $action = $body['action'] ?? null;
    if ($action === 'recovery_grant') {
        $event=$body['event_id'] ?? null;
        $fence=$body['after_generation'] ?? null;
        if (array_diff(array_keys($body),['action','event_id','affirmative','purpose','policy_version','after_generation'])
            || !is_int($event) || $event < 1 || $event > 4294967295
            || ($body['affirmative'] ?? null) !== true
            || ($body['purpose'] ?? null) !== 'recovery_reminders'
            || !is_string($body['policy_version'] ?? null)
            || $body['policy_version'] !== BrvtalRecoveryConsentFixture::policy()['version']
            || !array_key_exists('after_generation',$body)
            || ($fence !== null && (!is_int($fence) || $fence < 1))) {
            json_response(['ok'=>false,'error'=>'INVALID_REQUEST'],422);
        }
        if (!brvtalRecoveryBuyerAllowed($db,$buyer)) {
            json_response(['ok'=>false,'error'=>'PREFERENCE_UNAVAILABLE'],404);
        }
        try {
            $grant=BrvtalRecoveryConsentFixture::grant($db,$buyer,$event,true,$body['policy_version'],'account',$fence);
        } catch (DomainException) {
            $grant=null;
        }
        if ($grant === null) json_response(['ok'=>false,'error'=>'PREFERENCE_UNAVAILABLE'],404);
        json_response(['ok'=>true,'state'=>'active','generation'=>$grant]);
    }
    if ($action === 'recovery_optout') {
        $event=$body['event_id'] ?? null;
        if (!is_int($event) || $event < 1 || $event > 4294967295
            || array_diff(array_keys($body),['action','event_id'])) {
            json_response(['ok'=>false,'error'=>'INVALID_REQUEST'],422);
        }
        if (!brvtalRecoveryBuyerWithdraw($db,$buyer,$event)) {
            json_response(['ok'=>false,'error'=>'PREFERENCE_UNAVAILABLE'],404);
        }
        json_response(['ok'=>true,'state'=>'revoked']);
    }
    if (!in_array($action, ['qr','qr_stored'], true)
        || !is_string($body['ticket_id'] ?? null)
        || array_diff(array_keys($body), $action === 'qr'
            ? ['action','ticket_id','token'] : ['action','ticket_id'])
        || ($action === 'qr' && !is_string($body['token'] ?? null))) {
        json_response(['ok'=>false,'error'=>'INVALID_REQUEST'],422);
    }
    $download = $action === 'qr'
        ? brvtalBuyerAccountQr($db,$buyer,$body['ticket_id'],$body['token'])
        : brvtalBuyerAccountStoredQr($db,$buyer,$body['ticket_id']);
    json_response(['ok'=>true,'qr'=>$download['content'],'filename'=>$download['filename']]);
} catch (InvalidArgumentException) {
    json_response(['ok'=>false,'error'=>'INVALID_FILTER'],422);
} catch (DomainException) {
    // Uniform error for another buyer, revoked, used, refunded, expired or invalid token.
    json_response(['ok'=>false,'error'=>'TICKET_UNAVAILABLE'],404);
} catch (Throwable) {
    json_response(['ok'=>false,'error'=>'ACCOUNT_UNAVAILABLE'],503);
}
