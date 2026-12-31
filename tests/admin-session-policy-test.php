<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../api/admin-session-policy.php';

// Run the actual guard/endpoints against synthetic PHP sessions in a private
// temporary directory. Rejected requests must finish before connecting to DB.
if (($argv[1]??'')==='child') {
    ini_set('session.save_path',$argv[2]);
    $type=$argv[3]??'';
    if ($type==='persist-fail'||$type==='persist-ok') {
        $handler=new class($type==='persist-ok') implements SessionHandlerInterface {
            public function __construct(private bool $canWrite) {}
            public function open(string $path,string $name):bool{return true;}
            public function close():bool{return true;}
            public function read(string $id):string|false{return '';}
            public function write(string $id,string $data):bool{return $this->canWrite;}
            public function destroy(string $id):bool{return true;}
            public function gc(int $max_lifetime):int|false{return 0;}
        };
        session_set_save_handler($handler,true);
        session_name(BH_ADMIN_SESSION_NAME);
        session_start();
        $_SESSION=['synthetic'=>'value'];
        echo json_encode(['ok'=>bh_session_persist()]);exit;
    }
    if($type==='start-fail'){
        ini_set('session.save_path',$argv[2].'/nonexistent');
    }else{
        session_name($type==='family'?'BUBBAHUBSESSID':BH_ADMIN_SESSION_NAME);
        session_start();
        $_SESSION=$type==='anonymous'?[]:['bh_admin_authenticated'=>true,'bh_admin_last_activity'=>time()-((int)($argv[4]??0))];
    }
    $_SERVER['REQUEST_METHOD']=$type==='cross-origin'?'POST':'GET';
    $_SERVER['HTTP_HOST']='stage.example.test';
    if($type==='cross-origin'){
        $_SERVER['HTTP_ORIGIN']='https://other.example.test';
        $_SERVER['HTTP_SEC_FETCH_SITE']='cross-site';
    }
    if (($argv[5]??'')==='guard') {
        require __DIR__.'/../api/admin-session-guard.php';
        echo json_encode(['ok'=>true,'touched'=>$_SESSION['bh_admin_last_activity']>=time()-2]);exit;
    }
    $routes=['directory'=>'admin-user-directory.php','details'=>'admin-leader-details.php','actions'=>'admin-leader-actions.php','profiles'=>'admin-organiser-profiles.php','tests'=>'admin-test-users.php',
        'listing-settings'=>'admin-listing-checker-settings.php','listing-review'=>'admin-listing-review.php','listing-health'=>'admin-listing-health.php',
        'listing-schema'=>'admin-listing-schema-diagnostic.php','listing-one'=>'admin-listing-checker-run-one.php','venues'=>'admin-location-manage.php',
        'activities'=>'admin-activities.php','csv'=>'admin-import-export.php','legacy-check'=>'admin-listing-check.php'];
    $route=$routes[$argv[5]??'']??null;
    if (!$route) throw new RuntimeException('Unknown synthetic test route');
    require __DIR__.'/../api/'.$route;
    exit;
}
function expect(bool $value,string $label):void {
    if(!$value)throw new RuntimeException($label);
    echo 'PASS: '.$label.PHP_EOL;
}
$now=2000000000;$ok=['bh_admin_authenticated'=>true,'bh_admin_last_activity'=>$now-1799];
expect(bh_admin_session_state($ok,BH_ADMIN_SESSION_NAME,$now)==='valid','valid admin idle session');
expect(bh_admin_session_state($ok,'BUBBAHUBSESSID',$now)==='admin_login_required','family session rejected');
expect(bh_admin_session_state([],BH_ADMIN_SESSION_NAME,$now)==='admin_login_required','anonymous rejected');
foreach ([null,0,$now-1800,$now-9999,$now+1,'invalid',[]] as $i=>$last) {
    expect(bh_admin_session_state(['bh_admin_authenticated'=>true,'bh_admin_last_activity'=>$last],BH_ADMIN_SESSION_NAME,$now)==='admin_session_expired','invalid or expired timestamp '.$i);
}
$origin=['HTTP_HOST'=>'stage.example.test','HTTP_ORIGIN'=>'https://stage.example.test','HTTP_SEC_FETCH_SITE'=>'same-origin'];
expect(bh_admin_same_origin($origin),'same-origin HTTPS');
foreach ([['HTTP_ORIGIN'=>''],['HTTP_ORIGIN'=>'null'],['HTTP_ORIGIN'=>'http://stage.example.test'],['HTTP_ORIGIN'=>'https://stage.example.test:8443'],['HTTP_ORIGIN'=>'https://other.example.test'],['HTTP_SEC_FETCH_SITE'=>'same-site'],['HTTP_SEC_FETCH_SITE'=>'cross-site']] as $i=>$c) {
    expect(!bh_admin_same_origin(array_replace($origin,$c)),'reject unsafe origin '.$i);
}
expect(bh_admin_same_origin(['HTTP_HOST'=>'stage.example.test','HTTP_REFERER'=>'https://stage.example.test/admin/'],false),'same-origin Referer fallback for auth');
expect(bh_admin_valid_csrf('token','token')&&!bh_admin_valid_csrf('token','wrong')&&!bh_admin_valid_csrf('token',[])&&!bh_admin_valid_csrf('',''),'strict CSRF equality');
expect(bh_admin_json_request(['CONTENT_TYPE'=>'application/json; charset=utf-8'])&&!bh_admin_json_request(['CONTENT_TYPE'=>'application/jsonx']),'exact JSON media type');
expect(bh_admin_login_email_unchanged('leader@example.test','leader@example.test'),'unchanged linked login permitted');
expect(bh_admin_login_email_unchanged(null,''),'unlinked public profile save permitted');
expect(!bh_admin_login_email_unchanged(null,'leader@example.test'),'unlinked email cannot select an account');
expect(!bh_admin_login_email_unchanged('leader@example.test','other@example.test'),'login replacement rejected');
$dir=sys_get_temp_dir().'/bh-admin-policy-test-'.bin2hex(random_bytes(8));mkdir($dir,0700);
function child(string $dir,string $type,int $age,string $route):array {
    $process=proc_open([PHP_BINARY,__FILE__,'child',$dir,$type,(string)$age,$route],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if(!is_resource($process))throw new RuntimeException('Unable to start test process');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$status=proc_close($process);
    $data=json_decode($out,true);
    if($status!==0||!is_array($data)||trim($err)!=='')throw new RuntimeException('Synthetic route failed: '.$route);
    return $data;
}
try {
    expect(child($dir,'admin',30,'guard')['touched']===true,'actual guard refreshes valid session');
    expect(child($dir,'persist-ok',0,'guard')['ok']===true,'session persistence accepts successful write');
    expect(child($dir,'persist-fail',0,'guard')['ok']===false,'session persistence rejects failed write handler');
    expect(child($dir,'start-fail',0,'guard')['error']==='admin_session_unavailable','session storage unavailable fails closed');
    foreach(['directory','details','actions','profiles','tests','listing-settings','listing-review','listing-health','listing-schema','listing-one','venues','activities','csv','legacy-check'] as $route) {
        expect(child($dir,'admin',1801,$route)['error']==='admin_session_expired',$route.' rejects expired session before DB');
        expect(child($dir,'family',30,$route)['error']==='admin_login_required',$route.' rejects family session before DB');
        expect(child($dir,'anonymous',0,$route)['error']==='admin_login_required',$route.' rejects anonymous session before DB');
    }
    foreach(['activities','csv','legacy-check'] as $route) {
        expect(child($dir,'cross-origin',30,$route)['error']==='invalid_request_origin',$route.' rejects cross-origin POST before DB');
    }
} finally {
    foreach(glob($dir.'/sess_*')?:[] as $file)unlink($file);
    rmdir($dir);
}
