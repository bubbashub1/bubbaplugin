<?php
declare(strict_types=1);
/** Fail-closed administrator session guard for account APIs. */
require_once __DIR__.'/admin-session-policy.php';
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
$bhAdminState = bh_admin_start_session() ? bh_admin_session_state($_SESSION,session_name(),time()) : 'admin_login_required';
if ($bhAdminState !== 'valid') {
    if ($bhAdminState === 'admin_session_expired') bh_admin_clear_session();
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok'=>false,'error'=>$bhAdminState]);
    exit;
}
$_SESSION['bh_admin_last_activity'] = time();
