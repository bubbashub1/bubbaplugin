<?php
declare(strict_types=1);
require_once __DIR__.'/session-persistence.php';

const BH_ADMIN_SESSION_NAME = 'BUBBAHUB_ADMINSESSID';
const BH_ADMIN_IDLE_LIMIT = 1800;

// No family session, missing timestamp or future timestamp is an admin session.
function bh_admin_session_state(array $session, string $name, int $now): string {
    if ($name !== BH_ADMIN_SESSION_NAME || ($session['bh_admin_authenticated'] ?? false) !== true) {
        return 'admin_login_required';
    }
    $last = $session['bh_admin_last_activity'] ?? null;
    if ((!is_int($last) && !(is_string($last) && ctype_digit($last))) ||
        (int)$last < 1 || (int)$last > $now || $now - (int)$last >= BH_ADMIN_IDLE_LIMIT) {
        return 'admin_session_expired';
    }
    return 'valid';
}

function bh_admin_start_session(): bool {
    if (session_status() === PHP_SESSION_ACTIVE) return session_name() === BH_ADMIN_SESSION_NAME;
    ini_set('session.use_strict_mode','1');
    ini_set('session.use_only_cookies','1');
    session_name(BH_ADMIN_SESSION_NAME);
    $secure = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
    return @session_start() && session_name() === BH_ADMIN_SESSION_NAME;
}

// This cookie is dedicated to admin authentication. Never clear a family cookie.
function bh_admin_clear_session(): bool {
    if (session_status() === PHP_SESSION_ACTIVE && session_name() === BH_ADMIN_SESSION_NAME) {
        $_SESSION = [];
        return @session_regenerate_id(true);
    }
    return false;
}

function bh_admin_same_origin(array $server, bool $requireOrigin = true): bool {
    $host = (string)($server['HTTP_HOST'] ?? '');
    $origin = (string)($server['HTTP_ORIGIN'] ?? '');
    $site = strtolower((string)($server['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($host === '' || ($requireOrigin && $origin === '') ||
        ($site !== '' && !in_array($site,['same-origin','none'],true))) return false;
    $source = $origin !== '' ? $origin : (string)($server['HTTP_REFERER'] ?? '');
    if ($source === '') return false;
    $target = parse_url('https://' . $host);
    $from = parse_url($source);
    if (!is_array($target) || !is_array($from) || empty($target['host']) || empty($from['host']) ||
        isset($target['user']) || isset($target['pass']) || isset($target['path']) || isset($target['query']) ||
        isset($target['fragment']) || isset($from['user']) || isset($from['pass']) ||
        strtolower((string)($from['scheme'] ?? '')) !== 'https') return false;
    if ($origin !== '' && (isset($from['path']) || isset($from['query']) || isset($from['fragment']))) return false;
    return strtolower($target['host']) === strtolower($from['host']) &&
        (int)($target['port'] ?? 443) === (int)($from['port'] ?? 443);
}

function bh_admin_valid_csrf($expected, $provided): bool {
    return is_string($expected) && $expected !== '' && is_string($provided) &&
        $provided !== '' && hash_equals($expected,$provided);
}

function bh_admin_json_request(array $server): bool {
    return strtolower(trim(explode(';',(string)($server['CONTENT_TYPE'] ?? ''),2)[0])) === 'application/json';
}

// Protect legacy account links: public contact addresses do not identify login accounts.
function bh_admin_login_email_unchanged(?string $linkedEmail, $submitted): bool {
    if (!is_string($submitted)) return false;
    $submitted = trim($submitted);
    return $submitted === '' || ($linkedEmail !== null && strcasecmp($submitted,trim($linkedEmail)) === 0);
}
