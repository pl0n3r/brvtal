<?php
declare(strict_types=1);

// This route is a synthetic HTTP consumer only. Never load production config,
// a session, an order, or a bearer supplied outside the request body.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, max-age=0');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

$respond = static function (int $status, string $state): never {
    http_response_code($status);
    echo json_encode(['state'=>$state], JSON_THROW_ON_ERROR);
    exit;
};
$deny = static fn(): never => $respond(404, 'unavailable');
$base = (string)getenv('BRVTAL_TEST_DB_NAME');
$fixtureConfig = $GLOBALS['brvtalBootstrapConfigPath'] ?? null;
if (PHP_SAPI !== 'cli-server' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || getenv('BRVTAL_RECOVERY_CONSENT_FIXTURE') !== '1'
    || getenv('BRVTAL_INTEGRATION_TESTS') !== '1'
    || getenv('BRVTAL_TEST_DB_HOST') !== '127.0.0.1'
    || !preg_match('/^brvtal_test[a-zA-Z0-9_]*$/D', $base)
    || !defined('BRVTAL_SENTRY_TESTING') || BRVTAL_SENTRY_TESTING !== true
    || !is_string($fixtureConfig) || !is_file($fixtureConfig)) {
    $deny();
}

try {
    // Read only the disposable config explicitly injected by the test harness.
    // No fallback to config/config.php or a production key.
    $fixture = require $fixtureConfig;
    $connection = $fixture['db'] ?? [];
    $encoded = $fixture['recovery_unsubscribe_fixture_material'] ?? null;
    if (!is_array($connection) || ($connection['host'] ?? null) !== '127.0.0.1'
        || !is_string($connection['name'] ?? null)
        || !preg_match('/^' . preg_quote($base, '/') . '_recovery_consent_[0-9a-f]{8}$/D', $connection['name'])
        || !is_int($connection['port'] ?? null) || $connection['port'] < 1 || $connection['port'] > 65535
        || !is_string($connection['user'] ?? null) || !is_string($connection['pass'] ?? null)
        || !is_string($encoded) || !preg_match('/^[0-9a-f]{64}$/D', $encoded)
        || $encoded === str_repeat('0', 64)) {
        $deny();
    }
    $material = hex2bin($encoded);
    if ($material === false) {
        $deny();
    }
    $db = new PDO(
        'mysql:host=127.0.0.1;port=' . $connection['port'] . ';dbname=' . $connection['name'] . ';charset=utf8mb4',
        $connection['user'],
        $connection['pass'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_STRINGIFY_FETCHES=>false]
    );
    require_once __DIR__ . '/../../config/ticketing_recovery_unsubscribe.php';
    if (!BrvtalRecoveryConsentFixture::allowed($db)) {
        $deny();
    }
    if (($_SERVER['QUERY_STRING'] ?? '') !== '' || isset($_SERVER['HTTP_AUTHORIZATION'])
        || isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $respond(422, 'invalid_request');
    }
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        // Both representations are neutral, even for link scanners.
        header('Vary: Accept');
        require_once __DIR__ . '/../../config/recovery_unsubscribe_view.php';
        if (brvtalRecoveryUnsubscribeWantsHtml((string)($_SERVER['HTTP_ACCEPT'] ?? ''))) {
            brvtalRecoveryUnsubscribeView();
            exit;
        }
        $respond(200, 'confirmation_required');
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        $respond(405, 'invalid_request');
    }
    // The fixture runner supplies its exact bound origin out of band; never
    // derive authority from Host, forwarded headers or the request Origin.
    $loopback = (string)getenv('BRVTAL_RECOVERY_CONSENT_FIXTURE_ORIGIN');
    $port = (string)($_SERVER['SERVER_PORT'] ?? '');
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $local = preg_match('/^[1-9][0-9]{0,4}$/D', $port) === 1
        && (int)$port <= 65535 && $loopback === 'http://127.0.0.1:' . $port
        && $origin === $loopback;
    if ($origin !== 'https://www.brvtal.com.co' && !$local) {
        $respond(403, 'invalid_request');
    }
    if (!preg_match('/^application\/json(?:[ \t]*;[ \t]*charset=utf-8)?$/iD', (string)($_SERVER['CONTENT_TYPE'] ?? ''))) {
        $respond(415, 'invalid_request');
    }
    $length = (string)($_SERVER['CONTENT_LENGTH'] ?? '');
    if ($length !== '' && (!preg_match('/^[0-9]{1,3}$/D', $length) || (int)$length > 512)) {
        $respond(413, 'invalid_request');
    }
    $raw = file_get_contents('php://input', false, null, 0, 513);
    if (!is_string($raw) || strlen($raw) > 512) {
        $respond(413, 'invalid_request');
    }
    $body = json_decode($raw, true, 4);
    // The three fields are ASCII and have one unambiguous representation;
    // reject escaped/duplicate keys as well as unknown fields.
    if (!is_array($body) || count($body) !== 3 || array_diff(array_keys($body), ['action','affirmative','token'])
        || str_contains($raw, '\\') || preg_match_all('/"(?:action|affirmative|token)"[ \t\r\n]*:/', $raw) !== 3
        || ($body['action'] ?? null) !== 'unsubscribe' || ($body['affirmative'] ?? null) !== true
        || !is_string($body['token'] ?? null) || !preg_match('/^ru1\.[A-Za-z0-9_-]{104}$/D', $body['token'])) {
        $respond(422, 'invalid_request');
    }
    // Helper authenticates the capability and fences the generation under lock.
    if (!BrvtalRecoveryUnsubscribeFixture::revoke($db, $body['token'], $material)) {
        $deny();
    }
    $respond(200, 'revoked');
} catch (Throwable) {
    // Do not log exceptions, request bodies, bearer values or configuration.
    $deny();
}
