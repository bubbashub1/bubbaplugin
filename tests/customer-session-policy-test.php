<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../api/user-session-policy.php';
require_once __DIR__.'/../api/account-recovery.php';

if (($argv[1]??'')==='child') {
    $dir=$argv[2];$proof=$argv[3];$route=$argv[4];
    ini_set('session.save_path',$dir);
    $_SERVER['DOCUMENT_ROOT']=$dir.'/test-site';
    $_SERVER['REQUEST_METHOD']=str_starts_with($route,'leader-listing-import')?'POST':'GET';
    $_SERVER['HTTP_HOST']='stage.example.test';
    $_SERVER['HTTP_ORIGIN']='https://stage.example.test';
    $_SERVER['HTTP_SEC_FETCH_SITE']='same-origin';
    if($route==='my-hub-avatar') $_GET=['view'=>'child_avatar','id'=>'1'];
    if($route==='leader-listing-import-admin-expired'){
        session_name('BUBBAHUB_ADMINSESSID');session_id(bin2hex(random_bytes(16)));session_start();
        $_SESSION=['bh_admin_authenticated'=>true,'bh_admin_last_activity'=>time()-1801];
        $_COOKIE['BUBBAHUB_ADMINSESSID']=session_id();
        if(!session_write_close())throw new RuntimeException('Could not persist admin fixture');
        session_id(bin2hex(random_bytes(16)));$_SESSION=[];
    }
    session_name(BH_CUSTOMER_SESSION_NAME);session_start();
    $_SESSION=['bh_user_id'=>1,'bh_family_authenticated'=>true,'bh_csrf'=>'synthetic'];
    if ($proof!=='legacy') $_SESSION['bh_customer_proof']=$proof;
    if(str_starts_with($route,'leader-listing-import-admin-')) $_SESSION=[];
    if($route==='guard'){
        bh_customer_session_guard();
        echo json_encode(['ok'=>true,'id'=>$_SESSION['bh_user_id']]);exit;
    }
    if($route==='bootstrap'){
        bh_customer_session_guard(false);
        echo json_encode(['ok'=>true,'cleared'=>!isset($_SESSION['bh_user_id']) && !isset($_SESSION['bh_customer_proof'])]);exit;
    }
    $route=match($route){'my-hub-avatar'=>'my-hub','leader-listing-import-admin-expired','leader-listing-import-admin-missing'=>'leader-listing-import',default=>$route};
    $routes=['profile','my-hub','leader-faqs','leader-portal','volunteer-dashboard','claim-listing','planner','leader-listing-import','stripe-checkout','leader-portal-check','preferences','support'];
    if(!in_array($route,$routes,true))throw new RuntimeException('Unexpected route');
    require __DIR__.'/../api/'.$route.'.php';exit;
}
function check(bool $ok,string $label):void {
    if(!$ok)throw new RuntimeException($label);
    echo "PASS: $label\n";
}
function child(string $dir,string $proof,string $route):array {
    $p=proc_open([PHP_BINARY,__FILE__,'child',$dir,$proof,$route],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($p))throw new RuntimeException('Unable to start synthetic API process');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($p);
    $d=json_decode($out,true);
    if($code!==0||trim($err)!==''||!is_array($d))throw new RuntimeException('Synthetic endpoint failed: '.$route.' '.$err);
    return $d;
}

// CI-only loopback service, no real config or personal data. Fail if either
// persistent table already exists rather than touching any pre-existing rows.
$db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=bh_recovery_test;charset=utf8mb4','recovery_test','recovery_test_only',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
]);
$dir=sys_get_temp_dir().'/bh-sessions-'.bin2hex(random_bytes(8));
mkdir($dir,0700);mkdir($dir.'/test-site',0700);
file_put_contents($dir.'/database-config-test-site.php',"<?php return ['db'=>['host'=>'127.0.0.1','name'=>'bh_recovery_test','user'=>'recovery_test','pass'=>'recovery_test_only']];");
$created=[];
try {
    $db->exec("CREATE TABLE bh_users (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190) NOT NULL UNIQUE,password_hash VARCHAR(255) NULL,role VARCHAR(20) NOT NULL,status VARCHAR(20) NOT NULL) ENGINE=InnoDB");$created[]='bh_users';
    $db->exec("CREATE TABLE bh_password_resets (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,token_hash CHAR(64) NOT NULL UNIQUE,expires_at DATETIME NOT NULL,used_at DATETIME NULL,KEY idx_reset_user(user_id)) ENGINE=InnoDB");$created[]='bh_password_resets';
    $hash=password_hash('synthetic original',PASSWORD_DEFAULT);
    $db->prepare("INSERT INTO bh_users(email,password_hash,role,status) VALUES (?,?,'family','active')")->execute(['family@example.test',$hash]);
    $db->prepare("INSERT INTO bh_users(email,password_hash,role,status) VALUES (?,?,'family','active')")->execute(['other@example.test',$hash]);
    $user=bh_customer_account($db,1);
    $proof=bh_customer_account_proof($user);
    $otherProof=bh_customer_account_proof(bh_customer_account($db,2));
    $loggedIn=['bh_user_id'=>1,'bh_customer_proof'=>$proof];
    check(bh_customer_session_matches($loggedIn,$user),'valid account-bound session');
    check(!bh_customer_session_matches(['bh_user_id'=>1],$user),'legacy session requires sign-in');
    check(!bh_customer_session_matches($loggedIn,bh_customer_account($db,2)),'proof cannot authorise different user');
    check(child($dir,$proof,'guard')['id']===1,'real guard permits valid session');
    $issued=bh_reset_issue($db,'family@example.test');
    check(bh_reset_redeem($db,bh_reset_parse_token($issued['token']),password_hash('synthetic reset',PASSWORD_DEFAULT))===1,'real recovery changes account password');
    $current=bh_customer_account($db,1);
    check(!bh_customer_session_matches($loggedIn,$current),'first device proof revoked by reset');
    check(!bh_customer_session_matches($loggedIn,$current),'second device with old proof revoked');
    check(bh_customer_session_matches(['bh_user_id'=>2,'bh_customer_proof'=>$otherProof],bh_customer_account($db,2)),'other account unaffected');
    foreach(['profile','my-hub','my-hub-avatar','leader-faqs','leader-portal','volunteer-dashboard','claim-listing','planner','leader-listing-import','stripe-checkout','leader-portal-check','preferences','support'] as $route){
        $d=child($dir,$proof,$route);
        check(($d['error']??'')==='session_revoked',$route.' rejects pre-reset session');
    }
    check(child($dir,'legacy','profile')['error']==='session_revoked','actual profile rejects unstamped session');
    check(child($dir,'legacy','leader-listing-import-admin-missing')['error']==='admin_login_required','import rejects unauthenticated admin fallback');
    $expired=child($dir,'legacy','leader-listing-import-admin-expired');
    check(($expired['error']??'')==='admin_session_expired','import rejects expired separate admin session (received '.($expired['error']??'none').')');
    check(child($dir,$proof,'bootstrap')['cleared']===true,'auth bootstrap clears stale identity');
    $fresh=bh_customer_account_proof($current);
    check(child($dir,$fresh,'guard')['id']===1,'freshly authenticated session accepted');
    $db->exec("UPDATE bh_users SET email='new@example.test' WHERE id=1");
    check(!bh_customer_session_matches(['bh_user_id'=>1,'bh_customer_proof'=>$fresh],bh_customer_account($db,1)),'email change revokes previous session');
    $fresh=bh_customer_account_proof(bh_customer_account($db,1));
    $db->exec("UPDATE bh_users SET role='leader' WHERE id=1");
    check(!bh_customer_session_matches(['bh_user_id'=>1,'bh_customer_proof'=>$fresh],bh_customer_account($db,1)),'role change revokes previous session');
    $fresh=bh_customer_account_proof(bh_customer_account($db,1));
    $db->exec("UPDATE bh_users SET status='inactive' WHERE id=1");
    check(!bh_customer_session_matches(['bh_user_id'=>1,'bh_customer_proof'=>$fresh],bh_customer_account($db,1)),'inactive account rejected');
} finally {
    foreach(array_reverse($created) as $table)$db->exec("DROP TABLE `$table`");
    foreach(glob($dir.'/sess_*')?:[] as $f)unlink($f);
    unlink($dir.'/database-config-test-site.php');rmdir($dir.'/test-site');rmdir($dir);
}
