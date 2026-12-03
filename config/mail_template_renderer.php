<?php
declare(strict_types=1);
require_once __DIR__ . '/mail_template_catalog.php';

/** Snapshot of an allowed public image; never trust arbitrary URLs from templates. */
function brvtal_mail_delivery_media(PDO $pdo, ?int $id): ?string
{
    if ($id === null || $id < 1) return null;
    try {
        $query = $pdo->prepare("SELECT file_path FROM media
            WHERE id=? AND status='published' AND type='image' LIMIT 1");
        $query->execute([$id]);
        $path = $query->fetchColumn();
    } catch (PDOException) {
        return null;
    }
    if (!is_string($path) || !str_starts_with($path, '/uploads/')
        || str_contains($path, '..') || str_contains($path, '//')
        || preg_match('~[^/A-Za-z0-9_.-]~', $path)) return null;
    return 'https://www.brvtal.com.co' . $path;
}

/** Resolve the published revision in one read, before queueing; never render in a worker. */
function brvtal_mail_delivery_document(PDO $pdo, string $kind, string $scope = 'ticketing', ?int $version = null): array
{
    if (!in_array($scope, ['ticketing','forms'], true)) {
        throw new InvalidArgumentException('MAIL_TEMPLATE_UNKNOWN');
    }
    if ($version !== null && ($version < 1 || $scope !== 'ticketing'
        || !in_array($kind, ['event_cancelled','event_postponed'], true))) {
        throw new InvalidArgumentException('MAIL_TEMPLATE_UNKNOWN');
    }
    $defaults = brvtal_mail_template_definition($kind, $scope)['defaults'];
    $versionJoin = $version === null ? 'v.id=r.published_version_id' : 'v.id=?';
    try {
        $query = $pdo->prepare("SELECT v.id,v.document_json FROM mail_template_registry r
            JOIN mail_template_versions v ON {$versionJoin}
                AND v.template_id=r.id AND v.first_published_at IS NOT NULL
                AND v.discarded_at IS NULL
            WHERE r.template_key=? AND r.scope=? LIMIT 1");
        $query->execute($version === null ? [$kind,$scope] : [$version,$kind,$scope]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $error) {
        if ($version === null && in_array((string)$error->getCode(), ['42S02','42S22'], true)) {
            return ['source'=>'catalog','document'=>$defaults,'version'=>null];
        }
        throw $error;
    }
    if (!is_array($row)) {
        if ($version !== null) {
            throw new DomainException('MAIL_TEMPLATE_VERSION_MISSING');
        }
        return ['source'=>'catalog','document'=>$defaults,'version'=>null];
    }
    try {
        $decoded = json_decode((string)$row['document_json'], true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) throw new RuntimeException('MAIL_TEMPLATE_DOCUMENT_CORRUPTED');
        $valid = brvtal_mail_template_validate($kind, $scope, $decoded,
            $version === null ? static fn(int $id): bool => brvtal_mail_delivery_media($pdo, $id) !== null : null);
        return ['source'=>'published','document'=>$valid,'version'=>(int)$row['id']];
    } catch (Throwable) {
        // Published corrupt/revoked assets: fail closed, never send an attacker-edited HTML.
        throw new RuntimeException('MAIL_TEMPLATE_DOCUMENT_CORRUPTED');
    }
}

/** Server-only variables and CTA; the published document cannot provide its own URL. */
/**
 * Ticket links carry the QR secret only in the URL fragment, which browsers
 * never send to a server. Only the paid-order message may include them.
 *
 * @return list<array{label:string,url:string}>
 */
function brvtal_mail_delivery_tickets(string $kind, mixed $tickets, bool $fixture): array
{
    if ($tickets === null) return [];
    if ($kind !== 'payment_approved' || !is_array($tickets) || !array_is_list($tickets)
        || $tickets === [] || count($tickets) > 400) {
        throw new InvalidArgumentException('MAIL_TICKETS_INVALID');
    }
    $hosts = $fixture ? 'brvtal\.invalid' : '(?:www\.)?brvtal\.com\.co';
    $out = [];
    foreach ($tickets as $ticket) {
        $label = is_array($ticket) ? trim((string)($ticket['label'] ?? '')) : '';
        $url = is_array($ticket) ? (string)($ticket['url'] ?? '') : '';
        if ($label === '' || strlen($label) > 160 || preg_match('/[\x00-\x1f]/', $label)
            || !preg_match('~^https://' . $hosts . '/mi-cuenta/boleta#BRVTAL:T1:[a-f0-9]{32}:[A-Za-z0-9_-]{43}$~D', $url)) {
            throw new InvalidArgumentException('MAIL_TICKETS_INVALID');
        }
        $out[] = ['label'=>$label, 'url'=>$url];
    }
    return $out;
}

/** Only trusted published form metadata, never the visitor's submitted fields. */
function brvtal_mail_delivery_form_context(array $data): array
{
    if (array_diff(array_keys($data), ['form_key','form_name','entry_reference','link']) !== []
        || !is_string($data['form_key'] ?? null)
        || !preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $data['form_key'])
        || !is_string($data['entry_reference'] ?? null)
        || !preg_match('/\A[a-f0-9]{32}\z/D', $data['entry_reference'])
        || !is_string($data['form_name'] ?? null)
        || !is_string($data['link'] ?? null)) {
        throw new InvalidArgumentException('MAIL_FORM_FIELDS_INVALID');
    }
    $name = trim($data['form_name']);
    if (preg_match('/\A.{1,160}\z/uD', $name) !== 1
        || preg_match('/[^\p{Z}\s]/u', $name) !== 1
        || preg_match('~[\p{C}<>{}@]|(?:https?|javascript|data|vbscript|file):|//|\b[0-9]{10,}\b~iu', $name) !== 0) {
        throw new InvalidArgumentException('MAIL_FORM_NAME_INVALID');
    }
    return ['name'=>$name, 'key'=>$data['form_key'], 'reference'=>$data['entry_reference']];
}

function brvtal_mail_delivery_render(
    PDO $pdo, string $kind, array $data, string $scope = 'ticketing', ?int $version = null
): array {
    if (!in_array($scope, ['ticketing','forms'], true)) {
        throw new InvalidArgumentException('MAIL_TEMPLATE_UNKNOWN');
    }
    brvtal_mail_template_definition($kind, $scope);
    $form = $scope === 'forms' ? brvtal_mail_delivery_form_context($data) : null;
    if ($kind === 'ticket_recovery'
        && (array_diff(array_keys($data), ['event', 'link', 'order_number']) !== []
            || !is_string($data['event'] ?? null) || !is_string($data['link'] ?? null))) {
        throw new InvalidArgumentException('MAIL_RECOVERY_FIELDS_INVALID');
    }
    $eventNotice = in_array($kind, ['event_cancelled','event_postponed'], true);
    if ($eventNotice && (array_diff(array_keys($data), ['event','link']) !== []
        || !is_string($data['event'] ?? null) || !is_string($data['link'] ?? null)
        || preg_match('/[\x00-\x1f\x7f]/', $data['event']))) {
        throw new InvalidArgumentException('MAIL_EVENT_NOTICE_FIELDS_INVALID');
    }
    $event = trim((string)($data['event'] ?? ''));
    if ($event !== '' && (strlen($event) > 160 || preg_match('/[\r\n\x00-\x1f]/', $event))) {
        throw new InvalidArgumentException('MAIL_EVENT_INVALID');
    }
    if ($form === null && $event === '' && !in_array($kind, ['verify_account','reset_password'], true)) {
        throw new InvalidArgumentException('MAIL_EVENT_INVALID');
    }
    $link = (string)($data['link'] ?? '');
    $parts = parse_url($link);
    $host = is_array($parts) ? strtolower((string)($parts['host'] ?? '')) : '';
    $fixture = getenv('BRVTAL_TICKET_MAIL_TESTING') === '1' && $host === 'brvtal.invalid';
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
        || (!$fixture && !in_array($host, ['www.brvtal.com.co','brvtal.com.co'], true))
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
        || isset($parts['fragment']) || strpbrk($link,"\r\n") !== false || strlen($link) > 2048) {
        throw new InvalidArgumentException('MAIL_LINK_INVALID');
    }
    if ($form !== null) {
        // The authenticated inbox is the only forms destination. No entry ID,
        // bearer token, redirect, extra query parameter or fragment in the CTA.
        $formsUrl = $fixture ? 'https://brvtal.invalid/discadmin/?module=forms'
            : 'https://www.brvtal.com.co/discadmin/?module=forms';
        if ($link !== $formsUrl) {
            throw new InvalidArgumentException('MAIL_LINK_NOT_PROTECTED');
        }
    }
    if ($kind === 'ticket_recovery' || $eventNotice) {
        // Exact account URL: no bearer credential, query, fragment or alternate path.
        $accountUrl = $fixture ? 'https://brvtal.invalid/buyer/' : 'https://www.brvtal.com.co/buyer/';
        if ($link !== $accountUrl) {
            throw new InvalidArgumentException('MAIL_LINK_NOT_PROTECTED');
        }
    }
    if (in_array($kind, ['payment_approved','reminder'], true)
        && (isset($parts['query']) || !str_starts_with((string)($parts['path'] ?? ''), '/buyer/'))) {
        throw new InvalidArgumentException('MAIL_LINK_NOT_PROTECTED');
    }
    if (in_array($kind, ['verify_account','reset_password'], true)) {
        $expectedAction = $kind === 'verify_account' ? 'verify' : 'confirm-reset';
        parse_str((string)($parts['query'] ?? ''), $params);
        if ($fixture === false && (string)($parts['path'] ?? '') !== '/mi-cuenta/restablecer') {
            throw new InvalidArgumentException('MAIL_LINK_NOT_PROTECTED');
        }
        if (count($params) !== 2 || ($params['accion'] ?? null) !== $expectedAction
            || !is_string($params['token'] ?? null)
            || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $params['token'])) {
            throw new InvalidArgumentException('MAIL_LINK_NOT_PROTECTED');
        }
    }
    // A purchase-only server-generated URL, never an editable template URL.
    $guestPasswordLink = $data['guest_password_link'] ?? null;
    if (array_key_exists('guest_password_link', $data)
        && ($kind !== 'payment_approved' || !is_string($guestPasswordLink)
            || preg_match('~^https://www\.brvtal\.com\.co/mi-cuenta/restablecer\?accion=confirm-reset&token=[A-Za-z0-9_-]{43}&origen=compra$~D',
                $guestPasswordLink) !== 1)) {
        throw new InvalidArgumentException('MAIL_GUEST_PASSWORD_LINK_INVALID');
    }
    $tickets = brvtal_mail_delivery_tickets($kind, $data['tickets'] ?? null, $fixture);
    // #1950: the order number the buyer sees in Mi cuenta and in the Wompi reference.
    $orderNumber = $data['order_number'] ?? null;
    if ($orderNumber !== null && (!is_int($orderNumber) || $orderNumber < 1)) {
        throw new InvalidArgumentException('MAIL_ORDER_NUMBER_INVALID');
    }
    $resolved = brvtal_mail_delivery_document($pdo, $kind, $scope, $version);
    $copy = $resolved['document'];
    $replace = $form === null
        ? static fn(string $value): string => str_replace('{{event_name}}',$event,$value)
        : static fn(string $value): string => str_replace('{{form_name}}',$form['name'],$value);
    $subject=$replace((string)$copy['subject']);
    $title=$replace((string)$copy['title']);
    $message=$replace((string)$copy['message']);
    $cta=$replace((string)$copy['cta']);
    $footer=$replace((string)$copy['footer']);
    $preheader=$replace((string)$copy['preheader']);
    $theme=$copy['theme'];
    $escape=static fn(string $value): string => htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $logo=brvtal_mail_delivery_media($pdo, $theme['logo_media_id']);
    $hero=brvtal_mail_delivery_media($pdo, $theme['hero_media_id']);
    $logoMarkup=$logo===null ? '<strong style="letter-spacing:.12em">BRVTAL</strong>'
        : '<img alt="BRVTAL" width="145" src="'.$escape($logo).'" style="max-width:145px;height:auto">';
    $heroMarkup=$hero===null ? '' : '<p><img alt="" src="'.$escape($hero).'"
        style="max-width:100%;height:auto" width="560"></p>';
    $eventText=($event!=='' ? "Evento: ".$event."\n" : '').($orderNumber!==null ? 'Pedido: #'.$orderNumber."\n" : '');
    if ($form !== null) {
        $eventText = "Formulario: ".$form['name']." (".$form['key'].")\nReferencia: ".$form['reference']."\n";
    }
    $eventText=$eventText!=='' ? $eventText."\n" : '';
    $ticketText='';
    $ticketHtml='';
    foreach ($tickets as $ticket) {
        $ticketText.=$ticket['label'].': '.$ticket['url']."\n";
        $ticketHtml.='<p style="padding:6px 0"><a href="'.$escape($ticket['url']).'"'
            .' style="display:inline-block;padding:14px 18px;border:2px solid '.$theme['accent']
            .';color:'.$theme['foreground'].';text-decoration:underline;font-weight:bold">'
            .$escape($ticket['label']).'</a></p>';
    }
    if ($tickets !== []) {
        $ticketText="Tus boletas (abre cada enlace en la puerta para mostrar el QR; no lo compartas):\n"
            .$ticketText."\n";
        $ticketHtml='<p style="line-height:1.6"><strong>Tus boletas.</strong> Abre cada enlace en la puerta'
            .' para mostrar el código QR. No compartas este correo: quien tenga el enlace puede entrar.</p>'
            .$ticketHtml;
    }
    $guestText = $guestPasswordLink === null ? '' : "\n\n"
        . "Crea tu contraseña para entrar a Mi cuenta y ver tus pedidos:\n"
        . $guestPasswordLink . "\n"
        . "Enlace de un solo uso, válido durante 30 minutos. Si caduca, solicita otro desde Mi cuenta.";
    $guestHtml = $guestPasswordLink === null ? '' :
        '<p style="line-height:1.6">Crea tu contraseña para entrar a Mi cuenta y ver tus pedidos.</p>'
        .'<p style="padding:18px 0"><a href="'.$escape($guestPasswordLink).'"'
        .' style="display:inline-block;min-height:44px;padding:14px 18px;background:'.$theme['accent']
        .';color:'.$theme['background'].';text-decoration:underline;font-weight:bold">'
        .'Crea tu contraseña</a></p>'
        .'<p style="font-size:13px;line-height:1.5">Enlace de un solo uso, válido durante 30 minutos.'
        .' Si caduca, solicita otro desde Mi cuenta.</p>';
    $text=$title."\n\n".$eventText.$message."\n\n".$ticketText.$cta.': '.$link.$guestText."\n\n".$footer;
    $html='<!doctype html><html lang="es"><head><meta charset="utf-8">'
        .'<meta name="viewport" content="width=device-width,initial-scale=1"></head>'
        .'<body style="margin:0;padding:0;background:'.$theme['background'].';color:'.$theme['foreground'].';font-family:Arial,sans-serif">'
        .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">'
        .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px">'
        .'<tr><td style="padding:28px 20px;line-height:1.5">'
        .'<div style="display:none!important;max-height:0;overflow:hidden;opacity:0">'.$escape($preheader).'</div>'
        .$logoMarkup.$heroMarkup
        .'<h1 style="font-size:26px;line-height:1.3">'.$escape($title).'</h1>'
        .($event!==''?'<p><strong>Evento:</strong> '.$escape($event).'</p>':'')
        .($orderNumber!==null?'<p><strong>Pedido:</strong> #'.$orderNumber.'</p>':'')
        .($form!==null?'<p><strong>Formulario:</strong> '.$escape($form['name']).' ('.$escape($form['key']).')</p>'
            .'<p><strong>Referencia:</strong> '.$escape($form['reference']).'</p>':'')
        .'<p style="white-space:pre-line;line-height:1.6">'.nl2br($escape($message),false).'</p>'
        .$ticketHtml.$guestHtml
        .'<p style="padding:18px 0"><a href="'.$escape($link).'"'
        .' style="display:inline-block;padding:14px 18px;background:'.$theme['accent']
        .';color:'.$theme['background'].';text-decoration:underline;font-weight:bold">'
        .$escape($cta).'</a></p>'
        .'<p style="font-size:13px;line-height:1.5">'.$escape($footer).'</p>'
        .'</td></tr></table></td></tr></table></body></html>';
    if ($subject==='' || strlen($subject)>255 || strlen($text)>50000 || strlen($html)>150000) {
        throw new RuntimeException('MAIL_TEMPLATE_RENDER_INVALID');
    }
    return ['subject'=>$subject,'text'=>$text,'html'=>$html,'template'=>$kind,
        'template_key'=>$kind,'template_version'=>$resolved['version'],
        'template_source'=>$resolved['source']];
}
