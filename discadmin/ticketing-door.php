<?php
declare(strict_types=1);
require_once __DIR__.'/../config/admin_auth.php';
require_once __DIR__.'/../config/ticketing_staff_permissions.php';
require_once __DIR__.'/../config/public_visibility.php';
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
brvtal_admin_require();
try {
    $pdo=db();
    $operator=(int)($_SESSION['admin_id']??0);
    $role=$pdo->prepare('SELECT staff_role FROM admins WHERE id=? AND is_active=1 LIMIT 1');
    $role->execute([$operator]);
    $staffRole=(string)($role->fetchColumn()?:'');
    $canTest=brvtalTicketingCan($staffRole,'settings');
    if (!brvtalTicketingCan($staffRole, 'door')) {
        http_response_code(403);
        exit('Acceso no autorizado.');
    }
    if (isset($_GET['summary'])) {
        header('Content-Type: application/json; charset=utf-8');
        $id=filter_var($_GET['event_id']??null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if (!is_int($id)) {
            http_response_code(422);
            exit('{"ok":false}');
        }
        // #2022: the door must open for every selling state, not only 'published'.
        $active=brvtal_public_event_statuses()['active'];
        $event=$pdo->prepare('SELECT id FROM events WHERE id=? AND status IN ('
            .implode(',',array_fill(0,count($active),'?')).') LIMIT 1');
        $event->execute(array_merge([$id],$active));
        if (!$event->fetchColumn()) {
            http_response_code(404);
            exit('{"ok":false}');
        }
        $count=$pdo->prepare('SELECT outcome, COUNT(*) AS n FROM ticket_checkins WHERE event_id=? GROUP BY outcome');
        $count->execute([$id]);
        $summary=['accepted'=>0, 'rejected'=>0];
        foreach ($count->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (array_key_exists($row['outcome'], $summary)) {
                $summary[$row['outcome']] = (int)$row['n'];
            }
        }
        $recent=$pdo->prepare('SELECT operator_admin_id, device_id, outcome, reason_code, attempted_at_utc
            FROM ticket_checkins WHERE event_id=? ORDER BY id DESC LIMIT 12');
        $recent->execute([$id]);
        $audit=[];
        foreach ($recent->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $audit[]=['operator'=>(int)$row['operator_admin_id'],
                'device'=>substr(hash('sha256', (string)$row['device_id']), 0, 8),
                'outcome'=>$row['outcome'], 'reason'=>$row['reason_code'],
                'at'=>$row['attempted_at_utc'].' UTC'];
        }
        echo json_encode(['ok'=>true, 'summary'=>$summary, 'recent'=>$audit], JSON_THROW_ON_ERROR);
        exit;
    }
    if (($_SERVER['HTTP_X_BRVTAL_ADMIN_FRAGMENT'] ?? '') !== '1') {
        http_response_code(404);
        exit;
    }
    $active=brvtal_public_event_statuses()['active'];
    $eventsQ=$pdo->prepare('SELECT id, title, event_date FROM events WHERE status IN ('
        .implode(',',array_fill(0,count($active),'?')).') ORDER BY event_date DESC, id DESC LIMIT 100');
    $eventsQ->execute($active);
    $events=$eventsQ->fetchAll(PDO::FETCH_ASSOC);
    // event_date is Bogotá wall time; the door opens at that instant (see
    // brvtalTicketCheckinEventEligible). Only used to explain a rejection.
    $doorTz=new DateTimeZone('America/Bogota');
    foreach ($events as &$row) {
        $raw=trim((string)($row['event_date']??''));
        $start=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw, $doorTz);
        $row['opens']=$start&&$start->format('Y-m-d H:i:s')===$raw ? $start->format(DATE_ATOM) : '';
    }
    unset($row);
    $attendeesFixture = false;
    if (getenv('BRVTAL_TICKET_ATTENDEES_FIXTURE') === '1') {
        require_once __DIR__.'/../config/ticketing_attendees.php';
        $attendeesFixture = brvtalAttendeesFixture($config['db']['name'] ?? null)
            && brvtalAttendeesFixture($pdo->query('SELECT DATABASE()')->fetchColumn());
    }
} catch (Throwable) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    exit('No se pudo verificar el acceso o cargar los eventos.');
}
$csrf=brvtal_admin_csrf_token();
?>
<section class="door" data-door data-csrf="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
<header><p class="eyebrow">BRVTAL · STAFF</p><h1>Control de puerta</h1>
<p>Solo confirma la API del servidor. Sin conexión, no hay ingreso.</p>
</header>
<form data-door-form autocomplete="off">
<label for="door-event">Evento autorizado</label>
<select id="door-event" data-door-event required>
<option value="">Selecciona un evento publicado</option>
<?php foreach ($events as $event): ?>
<option value="<?= (int)$event['id'] ?>" data-door-opens="<?= htmlspecialchars($event['opens'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$event['title'], ENT_QUOTES, 'UTF-8') ?></option>
<?php endforeach; ?></select>
<p data-door-window hidden></p>
<?php if ($canTest): ?>
<label class="door-test-toggle"><input type="checkbox" role="switch" data-door-test autocomplete="off"> Modo prueba</label>
<p class="door-test-help">Comprueba el QR sin registrar ingreso ni consumir la boleta, aunque la puerta esté fuera de horario.</p>
<?php endif; ?>
<label for="door-qr">Código QR de entrada</label>
<input id="door-qr" name="qr" maxlength="256" autocomplete="off" autocapitalize="off"
 spellcheck="false" placeholder="Escanea o pega el código" required>
<div class="actions"><button type="submit" data-door-submit>Validar entrada</button>
<button type="button" data-door-camera>Usar cámara</button>
<button type="button" data-door-stop hidden>Detener cámara</button></div>
<video data-door-video playsinline muted hidden aria-label="Cámara para leer QR"></video>
<output data-door-camera-status>También puedes ingresar el código manualmente.</output>
</form>
<output data-door-result aria-live="assertive" data-state="idle">Ninguna entrada confirmada.</output>
<section aria-labelledby="door-summary-title"><h2 id="door-summary-title">Asistencia del evento</h2>
<output data-door-summary>Elige un evento para consultar la asistencia.</output>
<div data-door-audit aria-label="Últimos intentos de ingreso"></div></section>
<?php if ($attendeesFixture): ?>
<section data-door-attendees aria-labelledby="door-attendees-title">
<h2 id="door-attendees-title">Consulta de asistentes</h2>
<p>Historial de solo lectura. Datos de prueba; no autoriza el ingreso.</p>
<form data-attendees-filters autocomplete="off">
<label for="door-attendee-folio">Folio de soporte (opcional)</label>
<input id="door-attendee-folio" name="folio" maxlength="48" spellcheck="false" placeholder="E7-123">
<label for="door-attendee-state">Estado</label>
<select id="door-attendee-state" name="status">
<option value="">Todos</option><option value="issued">Emitida</option>
<option value="used">Usada</option><option value="revoked">Revocada</option>
<option value="refunded">Reembolsada</option><option value="unknown">Desconocido</option>
</select>
<button type="submit" disabled>Consultar</button>
</form>
<output data-attendees-status aria-live="polite">Selecciona un evento para consultar.</output>
<ul data-attendees-list aria-label="Registros de asistentes"></ul>
<button type="button" data-attendees-next disabled>Siguiente página</button>
</section>
<?php endif; ?>
</section>
