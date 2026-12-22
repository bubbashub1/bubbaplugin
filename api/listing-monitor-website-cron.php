<?php
declare(strict_types=1);
/**
 * CLI-only Listing Monitor website checker.
 * Reuses the existing findings/settings tables and appends check history.
 * It deliberately does not share the legacy check queue or run log: the
 * existing health worker uses those to control its own schedule.
 * It never edits, closes, hides or deletes an activity.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/listing-monitor-website-rules.php';
require_once __DIR__.'/listing-monitor-content-rules.php';
require_once __DIR__.'/db.php';
$db=bh_mysql();
$required=['bh_listing_checker_settings','bh_listing_check_findings','bh_listing_monitor_website_history','bh_listing_monitor_page_snapshots','bh_activities'];
$exists=$db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
foreach($required as $table){$exists->execute([$table]);if(!(int)$exists->fetchColumn()){fwrite(STDERR,"Listing Monitor migration required: ".$table." is missing.\n");exit(2);}}
$settings=[];foreach($db->query('SELECT setting_key,setting_value FROM bh_listing_checker_settings')->fetchAll(PDO::FETCH_ASSOC) as $row)$settings[$row['setting_key']]=$row['setting_value'];
$get=static fn(string $key,string $default=''): string => (string)($settings[$key]??$default);
if($get('website_monitor_enabled','0')!=='1'){echo "Website monitoring is disabled.\n";exit;}
if($get('website_monitor_paused','0')==='1'){echo "Website monitoring is paused.\n";exit;}
$lock=$db->query("SELECT GET_LOCK('bh_listing_monitor_websites',0)")->fetchColumn();
if((int)$lock!==1){echo "Website monitor is already running.\n";exit;}
require_once __DIR__.'/listing-monitor-http.php';
try{
 $columns=$db->query('SHOW COLUMNS FROM bh_activities')->fetchAll(PDO::FETCH_COLUMN);
 if(!in_array('id',$columns,true)||!in_array('website',$columns,true))throw new RuntimeException('Activity website field is unavailable.');
 $batch=max(1,min(30,(int)$get('website_monitor_batch_size','30')));
 $interval=max(1,min(24,(int)$get('website_monitor_interval_hours','4')));
 $runtime=max(30,min(600,(int)$get('website_monitor_max_runtime_seconds','240')));
 $deadline=microtime(true)+$runtime;
 // A changed URL is immediately due because the history match includes website_url.
 $sql="SELECT a.id AS activity_id,a.website AS website_url
       FROM bh_activities a
       WHERE a.website IS NOT NULL AND TRIM(a.website)<>''
       AND NOT EXISTS (
         SELECT 1 FROM bh_listing_monitor_website_history h
         WHERE h.activity_id=a.id AND h.website_url=a.website
           AND h.checked_at>DATE_SUB(NOW(),INTERVAL ".$interval." HOUR)
       )
       ORDER BY a.id ASC LIMIT ".$batch;
 $items=$db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
 $history=$db->prepare('INSERT INTO bh_listing_monitor_website_history(activity_id,website_url,outcome,http_status,evidence) VALUES(?,?,?,?,?)');
 $find=$db->prepare("SELECT id FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type=? ORDER BY id DESC LIMIT 1");
 $insert=$db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,candidate_json,finding_type,confidence,source_url,checked_at,review_status) VALUES('health',?,?,?,?,?,NOW(),'new')");
 $refresh=$db->prepare("UPDATE bh_listing_check_findings SET candidate_json=?,confidence=?,source_url=?,checked_at=NOW(),reviewed_at=IF(review_status='resolved',NULL,reviewed_at),review_status=IF(review_status='resolved','new',review_status) WHERE id=?");
 $resolve=$db->prepare("UPDATE bh_listing_check_findings SET review_status='resolved',reviewed_at=NOW() WHERE check_type='health' AND activity_id=? AND finding_type IN ('website_possible_closure','website_closure_indicated','website_temporary_closure','website_unable_to_verify') AND review_status IN ('new','follow_up')");
 $recent=$db->prepare('SELECT outcome FROM bh_listing_monitor_website_history WHERE activity_id=? AND website_url=? ORDER BY checked_at DESC,id DESC LIMIT 3');
 $activityColumns=$db->query('SHOW COLUMNS FROM bh_activities')->fetchAll(PDO::FETCH_COLUMN);
 $contentFields=array_values(array_filter(['description','contact_phone','contact_email','facebook_url','instagram_url','booking_url','opening_times','session_information'],static fn($field)=>in_array($field,$activityColumns,true)));
 $activityValues=$contentFields?$db->prepare('SELECT '.implode(',',$contentFields).' FROM bh_activities WHERE id=?'):null;
 $pageLatest=$db->prepare('SELECT extracted_fields FROM bh_listing_monitor_page_snapshots WHERE activity_id=? AND website_url=? ORDER BY id DESC LIMIT 1');
 $pageInsert=$db->prepare('INSERT INTO bh_listing_monitor_page_snapshots(activity_id,website_url,final_url,outcome,content_hash,extracted_fields,evidence) VALUES(?,?,? ,\'captured\',?,?,?)');
 $contentFind=$db->prepare("SELECT id FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type='website_content_change' AND review_status IN ('new','follow_up') ORDER BY id DESC LIMIT 1");
 $contentInsert=$db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,term_id,candidate_json,finding_type,confidence,source_url,checked_at,review_status) VALUES('health',?,NULL,?,'website_content_change',80,?,NOW(),'new')");
 $contentRefresh=$db->prepare("UPDATE bh_listing_check_findings SET candidate_json=?,confidence=80,source_url=?,checked_at=NOW() WHERE id=?");
 $counts=['healthy'=>0,'possible_closure'=>0,'closure_indicated'=>0,'temporary_closure'=>0,'unable_to_verify'=>0];
 $processed=0;
 foreach($items as $item){
  if(microtime(true)>$deadline)break;
  $id=(int)$item['activity_id'];$url=trim((string)$item['website_url']);$status=null;$evidence='';$outcome='unable_to_verify';$finalUrl=$url;
  try{
   $result=bh_lm_fetch($url);$status=$result['status'];$finalUrl=$result['url'];$classification=bh_lm_classify_response($status,$result['body']);$outcome=$classification['outcome'];$evidence=$classification['evidence'];
   if($status>=200&&$status<300&&$contentFields&&$activityValues){
    $extracted=bh_lmc_extract_page_fields($result['body'],$finalUrl);
    $captured=[];$capturedEvidence=[];
    foreach($contentFields as $field){
     $value=trim((string)($extracted['fields'][$field]??''));
     if($value!==''){$captured[$field]=$value;$capturedEvidence[$field]=(string)($extracted['evidence'][$field]??'');}
    }
    $capturedJson=json_encode($captured,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    $contentHash=hash('sha256',(string)$capturedJson);
    $pageLatest->execute([$id,$url]);$priorRaw=$pageLatest->fetchColumn();$prior=is_string($priorRaw)?(json_decode($priorRaw,true)?:[]):null;
    $pageInsert->execute([$id,$url,$finalUrl,$contentHash,$capturedJson,json_encode($capturedEvidence,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)]);
    $activityValues->execute([$id]);$live=$activityValues->fetch(PDO::FETCH_ASSOC)?:[];
    if(is_array($prior))$comparison=bh_lmc_compare_page_fields($prior,$captured,$live,$capturedEvidence);
    else $comparison=bh_lmc_find_missing_live_fields($captured,$live,$capturedEvidence);
    $changes=$comparison['changes'];$evidenceByField=$comparison['evidence'];
    if($changes){
     $note=is_array($prior)
      ?'The saved website now publishes different details from its previous checked snapshot. Compare each proposed field with the source before approval.'
      :'The saved website contains explicit details that are currently missing from this listing. Check each source value before approval.';
     $candidate=$changes+['evidence_by_field'=>$evidenceByField,'evidence_note'=>$note,'checked_url'=>$finalUrl,'checked_at'=>gmdate('c'),'source_kind'=>'saved_listing_website'];
     $candidateJson=json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
     $contentFind->execute([$id]);$existingContent=(int)($contentFind->fetchColumn()?:0);
     if($existingContent)$contentRefresh->execute([$candidateJson,$finalUrl,$existingContent]);
     else $contentInsert->execute([$id,$candidateJson,$finalUrl]);
    }
   }
  }catch(Throwable $e){$outcome='unable_to_verify';$evidence=substr($e->getMessage(),0,500);}
  $counts[$outcome]++;
  $recent->execute([$id,$url]);$previous=$recent->fetchAll(PDO::FETCH_COLUMN);
  $dead=in_array($outcome,['possible_closure','closure_indicated'],true);
  $consecutive=$dead?1:0;
  if($dead){foreach($previous as $prior){if(!in_array($prior,['possible_closure','closure_indicated'],true))break;$consecutive++;}}
  $history->execute([$id,$url,$outcome,$status,$evidence]);
  $processed++;
  if($outcome==='healthy'){$resolve->execute([$id]);}
  if(in_array($outcome,['possible_closure','closure_indicated','temporary_closure','unable_to_verify'],true)){
   $type='website_'.$outcome;
   $candidate=['website'=>$url,'checked_url'=>$finalUrl,'http_status'=>$status,'outcome'=>$outcome,'evidence_note'=>$evidence,'consecutive_dead_checks'=>$consecutive,'checked_at'=>gmdate('c'),'source'=>'Bubba Hub Listing Monitor','note'=>'Investigate this evidence. No listing status or public content has been changed.'];
   $confidence=$outcome==='closure_indicated'?95:($outcome==='possible_closure'?70:50);
   $find->execute([$id,$type]);$existing=$find->fetchColumn();
   $json=json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
   if($existing)$refresh->execute([$json,$confidence,$url,(int)$existing]);
   else $insert->execute([$id,$json,$type,$confidence,$url]);
  }
 }
 echo json_encode(['checked'=>$processed,'due_found'=>count($items),'results'=>$counts,'interval_hours'=>$interval,'runtime_limit_seconds'=>$runtime,'message'=>'Website checks append private history and reuse the existing findings table. No activity listings were edited or unpublished.'],JSON_UNESCAPED_SLASHES)."\n";
}catch(Throwable $e){error_log('Listing Monitor website worker: '.$e->getMessage());fwrite(STDERR,'Website monitor failed: '.$e->getMessage()."\n");exit(1);}
finally{$db->query("SELECT RELEASE_LOCK('bh_listing_monitor_websites')");}
