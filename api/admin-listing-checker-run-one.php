<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
require_once __DIR__.'/admin-session-guard.php';
require_once __DIR__.'/db.php';
require_once __DIR__.'/lib/listing-checker-cycle.php';
require_once __DIR__.'/lib/listing-directory-schema.php';
function bh_lcro_reply(int $status,array $data): never {
    http_response_code($status);
    echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
$_SESSION['bh_listing_checker_one_csrf']??=bin2hex(random_bytes(32));
$method=$_SERVER['REQUEST_METHOD']??'GET';
if($method==='POST'){
    $origin=(string)($_SERVER['HTTP_ORIGIN']??'');
    $host=strtolower((string)($_SERVER['HTTP_HOST']??''));
    if($host===''||strtolower($origin)!=='https://'.$host||strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE']??''))==='cross-site')bh_lcro_reply(403,['ok'=>false,'error'=>'Same-origin HTTPS request required.']);
    if((int)($_SERVER['CONTENT_LENGTH']??0)>8192)bh_lcro_reply(413,['ok'=>false,'error'=>'Request too large.']);
    $raw=file_get_contents('php://input',false,null,0,8193);
    if(!is_string($raw)||strlen($raw)>8192)bh_lcro_reply(413,['ok'=>false,'error'=>'Request too large.']);
    $input=json_decode($raw,true);
    if(!is_array($input)||!is_string($input['csrf']??null)||!hash_equals((string)$_SESSION['bh_listing_checker_one_csrf'],$input['csrf']))bh_lcro_reply(403,['ok'=>false,'error'=>'Security check failed. Refresh and try again.']);
    $rawId=$input['id']??null;
}elseif($method==='GET'){$rawId=$_GET['id']??null;}
else{bh_lcro_reply(405,['ok'=>false,'error'=>'GET or POST required.']);}
$id=is_int($rawId)||is_string($rawId)?filter_var($rawId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
if($id===false)bh_lcro_reply(422,['ok'=>false,'error'=>'A valid saved listing is required.']);
$csrf=(string)$_SESSION['bh_listing_checker_one_csrf'];
if(!session_write_close())bh_lcro_reply(503,['ok'=>false,'error'=>'Admin session unavailable.']);
try{
    $db=bh_mysql();
    foreach(['bh_listing_checker_settings','bh_listing_check_queue','bh_listing_check_findings','bh_activities'] as $table){
        $check=$db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
        $check->execute([$table]);if(!(int)$check->fetchColumn())bh_lcro_reply(503,['ok'=>false,'error'=>'Listing Checker database preparation is required.']);
    }
    $activity=$db->prepare('SELECT id FROM bh_activities WHERE id=?');$activity->execute([$id]);
    if(!$activity->fetchColumn())bh_lcro_reply(404,['ok'=>false,'error'=>'Listing not found.']);
    if($method==='POST'){
        if(bh_listing_worker_identity_issues($db))bh_lcro_reply(409,['ok'=>false,'error'=>'Listing record identities are not verified. No individual check queued.']);
        // Use the exact worker lock; never race a running check or replace another queued target.
        if((int)$db->query("SELECT GET_LOCK('bh_listing_checker_health',0)")->fetchColumn()!==1)bh_lcro_reply(409,['ok'=>false,'error'=>'Health worker is busy. Please try again shortly.']);
        try{$accepted=bh_listing_request_health_one($db,(int)$id);}
        finally{$db->query("SELECT RELEASE_LOCK('bh_listing_checker_health')");}
        if(!$accepted)bh_lcro_reply(409,['ok'=>false,'error'=>'Another individual listing is queued. Wait for it to finish.']);
        bh_lcro_reply(200,['ok'=>true,'message'=>'Individual check queued. The next eligible server health worker run will check only this listing.']);
    }
    $settings=bh_listing_worker_settings($db);$target=bh_listing_manual_health_target($settings);
    $queue=$db->prepare("SELECT status,last_checked_at,next_check_at FROM bh_listing_check_queue WHERE check_type='health' AND target_id=? AND target_term_id=0 LIMIT 1");$queue->execute([$id]);
    $findings=$db->prepare("SELECT finding_type,review_status,checked_at FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND review_status NOT IN('resolved','incorrect','rejected') ORDER BY checked_at DESC,id DESC LIMIT 40");$findings->execute([$id]);
    bh_lcro_reply(200,['ok'=>true,'csrf'=>$csrf,'queue'=>$queue->fetch(PDO::FETCH_ASSOC)?:null,'findings'=>$findings->fetchAll(PDO::FETCH_ASSOC),'manual_queued'=>$target===(int)$id,'another_queued'=>$target!==0&&$target!==(int)$id,'enabled'=>($settings['health_enabled']??'0')==='1','paused'=>($settings['health_paused']??'0')==='1']);
}catch(Throwable $e){error_log('Individual listing health check: '.$e->getMessage());bh_lcro_reply(500,['ok'=>false,'error'=>'Unable to load or queue this listing check.']);}
