<?php
declare(strict_types=1);

require_once __DIR__.'/api/admin-session-policy.php';
$bhAdminStarted = bh_admin_start_session();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Pragma: no-cache');

function respond(int $s, array $d): void {
    if (session_status() === PHP_SESSION_ACTIVE && session_name() === BH_ADMIN_SESSION_NAME && !bh_session_persist()) {
        error_log('Admin session persistence failed');
        $s = 503;
        $d = ['ok'=>false,'error'=>'admin_session_unavailable'];
    }
    http_response_code($s);
    echo json_encode($d);
    exit;
}

if (!$bhAdminStarted) {
    if (session_status() === PHP_SESSION_ACTIVE && session_name() !== BH_ADMIN_SESSION_NAME) respond(401, ['ok'=>false,'error'=>'admin_login_required']);
    respond(503, ['ok'=>false,'error'=>'admin_session_unavailable']);
}

// Root deployment: resolve the server-only configuration without exposing it to the browser.
$configCandidates = array_filter([
    dirname(__DIR__) . '/github-deploy-config.php',
    dirname($_SERVER['DOCUMENT_ROOT'] ?? '') . '/github-deploy-config.php',
    ($_SERVER['DOCUMENT_ROOT'] ?? '') . '/github-deploy-config.php',
    '/github-deploy-config.php'
]);
$f = '';
foreach ($configCandidates as $candidate) {
    if (is_file($candidate)) {
        $f = $candidate;
        break;
    }
}
if (!is_file($f)) {
    respond(503, ['ok'=>false, 'error'=>'Admin authentication is not configured on the server.']);
}
$c = require $f;
if (!is_array($c)) {
    respond(503, ['ok'=>false, 'error'=>'Invalid server configuration.']);
}

$a = (string)($_GET['action'] ?? 'check');

if ($a === 'login') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(405, ['ok'=>false, 'error'=>'POST required']);
    }
    if (!bh_admin_same_origin($_SERVER, false)) respond(403, ['ok'=>false,'error'=>'Invalid request origin']);

    if (!bh_admin_json_request($_SERVER)) respond(415, ['ok'=>false,'error'=>'JSON required']);
    $i = json_decode((string)file_get_contents('php://input'), true);
    $u = is_array($i) ? trim((string)($i['username'] ?? '')) : '';
    $p = is_array($i) ? (string)($i['password'] ?? '') : '';
    $eu = (string)($c['admin_username'] ?? '');
    $ep = (string)($c['admin_password'] ?? '');

    if ($eu === '' || $ep === '' || !hash_equals($eu, $u) || !hash_equals($ep, $p)) {
        respond(401, ['ok'=>false, 'error'=>'Invalid username or password.']);
    }

    if (!bh_admin_clear_session()) respond(503, ['ok'=>false,'error'=>'Could not initialise admin session.']);
    $_SESSION['bh_admin_authenticated'] = true;
    $_SESSION['bh_admin_username'] = $eu;
    $_SESSION['bh_admin_last_activity'] = time();
    respond(200, ['ok'=>true]);
}

if ($a === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(405, ['ok'=>false, 'error'=>'POST required']);
    }
    if (!bh_admin_same_origin($_SERVER, false)) respond(403, ['ok'=>false,'error'=>'Invalid request origin']);
    if (!bh_admin_clear_session()) respond(503, ['ok'=>false,'error'=>'admin_session_unavailable']);
    respond(200, ['ok'=>true]);
}

if ($a === 'heartbeat' || $a === 'check') {
    if ($a === 'heartbeat') {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(405, ['ok'=>false,'error'=>'POST required']);
        if (!bh_admin_same_origin($_SERVER,false)) respond(403, ['ok'=>false,'error'=>'Invalid request origin']);
    } elseif (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        respond(405, ['ok'=>false,'error'=>'GET required']);
    }
    $state = bh_admin_session_state($_SESSION,session_name(),time());
    if ($state !== 'valid') {
        if ($state === 'admin_session_expired') bh_admin_clear_session();
        respond(401, ['ok'=>false,'error'=>$state]);
    }
    // A passive check must not extend the idle deadline.
    if ($a === 'heartbeat') $_SESSION['bh_admin_last_activity'] = time();
    respond(200, ['ok'=>true]);
}
respond(400, ['ok'=>false,'error'=>'Unknown action']);
