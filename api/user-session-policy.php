<?php
declare(strict_types=1);
require_once __DIR__.'/session-persistence.php';

/** Customer authentication only. Never read or mutate the separate admin cookie. */
const BH_CUSTOMER_SESSION_NAME='BUBBAHUBSESSID';

function bh_customer_session_start(): bool {
    if (session_status()===PHP_SESSION_ACTIVE) return session_name()===BH_CUSTOMER_SESSION_NAME;
    ini_set('session.use_strict_mode','1');
    ini_set('session.use_only_cookies','1');
    session_name(BH_CUSTOMER_SESSION_NAME);
    $secure=(!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS'])!=='off') ||
        (($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
    return @session_start() && session_name()===BH_CUSTOMER_SESSION_NAME;
}

/** A server-only digest of the credential state, not a token supplied by browsers. */
function bh_customer_account_proof(array $user): string {
    return hash('sha256',"bh-customer-session-v1\0".json_encode([
        (int)$user['id'],(string)$user['email'],(string)($user['password_hash']??''),
        (string)$user['role'],(string)$user['status']
    ],JSON_THROW_ON_ERROR));
}

function bh_customer_account(PDO $db,int $id): ?array {
    $q=$db->prepare("SELECT id,email,password_hash,role,status FROM bh_users WHERE id=? LIMIT 1");
    $q->execute([$id]);$user=$q->fetch(PDO::FETCH_ASSOC);
    return is_array($user)?$user:null;
}

function bh_customer_session_matches(array $session,?array $user): bool {
    $proof=$session['bh_customer_proof']??null;
    return $user!==null && (int)($user['id']??0)>0 &&
        (int)($session['bh_user_id']??0)===(int)$user['id'] &&
        ($user['status']??'')==='active' &&
        in_array($user['role']??'',['family','leader','organiser','volunteer'],true) &&
        is_string($proof) && preg_match('/\A[a-f0-9]{64}\z/',$proof)===1 &&
        hash_equals($proof,bh_customer_account_proof($user));
}

/** Stamp only a currently authenticated account. An expected snapshot is
 * mandatory for password-based login to prevent a racing reset being bypassed. */
function bh_customer_bind(PDO $db,int $id,?array $expected=null,?string $context=null): bool {
    if (session_status()!==PHP_SESSION_ACTIVE || session_name()!==BH_CUSTOMER_SESSION_NAME) return false;
    $user=bh_customer_account($db,$id);
    if (!$user || ($user['status']??'')!=='active' ||
        !in_array($user['role']??'',['family','leader','organiser','volunteer'],true)) return false;
    if ($context!==null) {
        $allowed=match($context) {
            'family'=>['family','organiser','leader'],'leader'=>['leader'],'volunteer'=>['volunteer'],default=>[]
        };
        if (!in_array($user['role'],$allowed,true)) return false;
    }
    $proof=bh_customer_account_proof($user);
    if ($expected!==null && !hash_equals(bh_customer_account_proof($expected),$proof)) return false;
    $_SESSION['bh_user_id']=$id;
    $_SESSION['bh_customer_proof']=$proof;
    unset($_SESSION['bh_admin_authenticated']);
    return true;
}

function bh_customer_clear(): void {
    if (session_status()===PHP_SESSION_ACTIVE && session_name()===BH_CUSTOMER_SESSION_NAME) {
        $_SESSION=[];
        session_regenerate_id(true);
    }
}

function bh_customer_session_reply(int $status,string $error): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode(['ok'=>false,'error'=>$error,'message'=>$status===503?'Your session could not be checked. Please try again.':'Please sign in again.']);
    exit;
}

/**
 * Apply before reading any customer-session identity or accessing private data.
 * Guests remain guests. Legacy/stale sessions are cleared; an authenticated
 * request is never silently converted into a guest mutation. Auth bootstrap
 * may opt out of the 401 so it can issue a new anonymous CSRF token.
 */
function bh_customer_session_guard(bool $rejectRevoked=true): void {
    if (!bh_customer_session_start()) bh_customer_session_reply(503,'session_unavailable');
    $claimed=isset($_SESSION['bh_user_id']) || isset($_SESSION['bh_customer_proof']) ||
        !empty($_SESSION['bh_family_authenticated']) || !empty($_SESSION['bh_leader_authenticated']) ||
        !empty($_SESSION['bh_admin_authenticated']);
    if (!$claimed) return;
    $id=(int)($_SESSION['bh_user_id']??0);
    $valid=false;
    if ($id>0 && is_string($_SESSION['bh_customer_proof']??null) && empty($_SESSION['bh_admin_authenticated'])) {
        try {
            require_once __DIR__.'/db.php';
            $valid=bh_customer_session_matches($_SESSION,bh_customer_account(bh_mysql(),$id));
        } catch(Throwable $e) {
            error_log('Bubba Hub customer session validation unavailable');
            bh_customer_session_reply(503,'session_validation_unavailable');
        }
    }
    if ($valid) return;
    bh_customer_clear();
    if ($rejectRevoked) bh_customer_session_reply(401,'session_revoked');
}
