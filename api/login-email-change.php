<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
require_once __DIR__.'/login-email-change-policy.php';
function ec_reply(int $status,array $data): never {
    http_response_code($status);echo json_encode($data);exit;
}
function ec_origin(): string {
    $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
    if(!in_array($host,['bubbahub.co.uk','www.bubbahub.co.uk','staging.bubbahub.co.uk'],true))return '';
    $base='https://'.$host;
    if(($_SERVER['HTTP_ORIGIN']??'')!==$base)return '';
    if(isset($_SERVER['HTTP_SEC_FETCH_SITE'])&&$_SERVER['HTTP_SEC_FETCH_SITE']!=='same-origin')return '';
    return $base;
}
function ec_limit(PDO $db,string $bucket,int $max): void {
    // Reuse the existing auth rate counter scheme (no extra rate-limit table).
    $window=intdiv(time(),3600);$key=hash('sha256','email-change:'.$bucket);
    $db->prepare("INSERT INTO bh_rate_limit_counters(bucket,window_seconds,window_key,attempts) VALUES (?,3600,?,1) ON DUPLICATE KEY UPDATE attempts=attempts+1")->execute([$key,$window]);
    $q=$db->prepare("SELECT attempts FROM bh_rate_limit_counters WHERE bucket=? AND window_seconds=3600 AND window_key=?");$q->execute([$key,$window]);
    if((int)$q->fetchColumn()>$max)ec_reply(429,['ok'=>false,'message'=>'Too many attempts. Please try again later.']);
}
if(($_SERVER['REQUEST_METHOD']??'')!=='POST')ec_reply(405,['ok'=>false,'message'=>'POST required.']);
$base=ec_origin();
if($base==='')ec_reply(403,['ok'=>false,'message'=>'Invalid request origin.']);
if(strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''),2)[0]))!=='application/json')ec_reply(415,['ok'=>false,'message'=>'JSON required.']);
$b=json_decode((string)file_get_contents('php://input',false,null,0,16384),true);
if(!is_array($b))ec_reply(400,['ok'=>false,'message'=>'Invalid request.']);
$action=$_GET['action']??'';
if(!in_array($action,['request','confirm'],true))ec_reply(400,['ok'=>false,'message'=>'Unknown action.']);
try {
    if($action==='request'){
        bh_customer_session_guard();
        $uid=(int)($_SESSION['bh_user_id']??0);
        $csrf=$b['csrf']??null;$expected=$_SESSION['bh_csrf']??null;
        if($uid<1||!is_string($csrf)||!is_string($expected)||$csrf===''||!hash_equals($expected,$csrf))
            ec_reply(403,['ok'=>false,'message'=>'Sign in again to request an email change.']);
        $next=bh_ec_email($b['new_email']??null);$pw=$b['current_password']??null;
        if($next===''||!is_string($pw)||$pw===''||strlen($pw)>1024)
            ec_reply(422,['ok'=>false,'message'=>'Enter your current password and a valid new email address.']);
    } else {
        $token=bh_ec_parse($b['token']??null);
        if($token===null)ec_reply(400,['ok'=>false,'message'=>'This confirmation link is no longer valid.']);
    }
    require_once __DIR__.'/db.php';$db=bh_mysql();
    if(!bh_ec_table($db,'bh_login_email_changes')||!bh_ec_table($db,'bh_rate_limit_counters'))
        ec_reply(503,['ok'=>false,'message'=>'Email changes are not available yet. Contact Bubba Hub support.']);
    $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
    ec_limit($db,$action.':ip:'.$ip,$action==='request'?12:40);
    $db->exec("DELETE FROM bh_login_email_changes WHERE expires_at<=NOW()");
    if($action==='confirm'){
        $result=bh_ec_confirm($db,$token);
        if($result==='invalid')ec_reply(400,['ok'=>false,'message'=>'This confirmation link is invalid, expired or already used.']);
        ec_reply(200,['ok'=>true,'complete'=>$result==='complete','message'=>$result==='complete'?'Your login email has changed. Sign in using the new email address.':'Email confirmed. Open the other confirmation email to finish the change.']);
    }
    ec_limit($db,'request:user:'.$uid,3);
    // Close the PHP lock before external email delivery; token/account proof remains bound.
    $snapshot=$_SESSION;session_write_close();
    $issued=bh_ec_issue($db,$snapshot,$next,$pw);
    if($issued===null)ec_reply(409,['ok'=>false,'message'=>'We could not start this change. Confirm your password and email, or contact support if your account is linked to Google, Facebook or a legacy organiser record.']);
    require_once __DIR__.'/mailer.php';
    $delivered=true;
    foreach(['old','new'] as $side){
        $url=$base.'/account/confirm-login-email.html#token='.rawurlencode($issued[$side.'_token']);
        $safe=htmlspecialchars($url,ENT_QUOTES,'UTF-8');
        $subject='Confirm your Bubba Hub login email change';
        $plain="A Bubba Hub login email change was requested. Both addresses must confirm within 30 minutes.\nConfirm: ".$url."\nIf you did not request this, ignore the email and secure your account.";
        $html='<p>A Bubba Hub login email change was requested. Both addresses must confirm within 30 minutes.</p><p><a href="'.$safe.'">Confirm this email address</a></p><p>If you did not request this, ignore this message and secure your account.</p>';
        try { if(!bh_send_smtp_mail($issued[$side.'_email'],$subject,$html,$plain))$delivered=false; }
        catch(Throwable $e){$delivered=false;}
    }
    if(!$delivered){
        $db->prepare("DELETE FROM bh_login_email_changes WHERE request_id=?")->execute([$issued['id']]);
        ec_reply(503,['ok'=>false,'message'=>'We could not send both confirmations. Any still-pending request has been cancelled. Please try again later.']);
    }
    ec_reply(200,['ok'=>true,'message'=>'Check both email inboxes and confirm each link within 30 minutes. Your current login email stays unchanged until both are confirmed.']);
} catch(Throwable $e){
    error_log('Bubba Hub login email change unavailable');
    ec_reply(503,['ok'=>false,'message'=>'Email change is temporarily unavailable. Please try again later.']);
}
