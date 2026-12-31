<?php
declare(strict_types=1);
/** Independent daily running-status evidence monitor; never modifies directory listings. */
if(PHP_SAPI !== 'cli'){http_response_code(404);exit;}
require_once __DIR__.'/db.php';
require_once __DIR__.'/lib/listing-checker-cycle.php';
require_once __DIR__.'/lib/listing-directory-schema.php';
require_once __DIR__.'/lib/safe-fetch.php';
require_once __DIR__.'/lib/listing-activity-evidence.php';
require_once __DIR__.'/lib/listing-content-monitor.php';
require_once __DIR__.'/lib/listing-research-targets.php';
$db=bh_mysql();
$settings=bh_listing_worker_settings($db);
if(($settings['monitor_enabled']??'0')!=='1'||($settings['monitor_paused']??'0')==='1'){echo "Activity monitoring disabled or paused\n";exit;}
$now=new DateTimeImmutable('now',new DateTimeZone($settings['timezone']??'Europe/London'));
$days=json_decode($settings['active_days']??'[1,2,3,4,5,6,7]',true)?:[1,2,3,4,5,6,7];
if(!in_array((int)$now->format('N'),array_map('intval',$days),true))exit;
$clock=$now->format('H:i');$start=$settings['window_start']??'00:00';$end=$settings['window_end']??'23:59';
if(($start<=$end&&($clock<$start||$clock>$end))||($start>$end&&$clock>$end&&$clock<$start))exit;
if((int)$db->query("SELECT GET_LOCK('bh_listing_checker_monitor',0)")->fetchColumn()!==1)exit;
$runId=0;
try{
 if(bh_listing_worker_identity_issues($db)){fwrite(STDERR,"Listing Checker blocked: database record IDs are not verified. Requests, cursor and run history unchanged.\n");return;}
 if(!bh_listing_claim_day($db,'monitor',$now))return;
 $settings=bh_listing_worker_settings($db);
 // Reuse health run/finding categories to avoid a new table or enum migration.
 $run=$db->prepare("INSERT INTO bh_listing_check_runs(check_type,status,started_at,summary_json) VALUES('health','running',NOW(),?)");
 $run->execute([json_encode(['worker'=>'activity_monitor'])]);$runId=(int)$db->lastInsertId();
 $cols=$db->query('SHOW COLUMNS FROM bh_activities')->fetchAll(PDO::FETCH_COLUMN);
 if(!in_array('title',$cols,true))throw new RuntimeException('Activity title column unavailable.');
 $tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
 $orgCols=in_array('bh_organisers',$tables,true)?$db->query('SHOW COLUMNS FROM bh_organisers')->fetchAll(PDO::FETCH_COLUMN):[];
 $join=in_array('organiser_id',$cols,true)&&in_array('id',$orgCols,true);
 $select=array_merge(['a.id','a.title'],bh_listing_research_venue_projection(bh_listing_directory_schema($db)));
 foreach(['website','town','region','postcode','category','status'] as $field)if(in_array($field,$cols,true))$select[]='a.`'.$field.'`';
 if($join)foreach(['website','organisation_name'] as $field)if(in_array($field,$orgCols,true))$select[]='o.`'.$field.'` AS organiser_'.$field;
 $limit=max(1,min(100,(int)($settings['batch_size']??30)));
 $requests=0;$budget=max(1,min(30,(int)($settings['request_limit']??30)));
 $deadline=microtime(true)+max(30,min(600,(int)($settings['max_runtime_seconds']??240)));
 [$title,$id]=bh_listing_cursor($settings,'monitor');
 $titleExpr="COALESCE(a.title,'')";
 $query=$db->prepare('SELECT '.implode(',',$select).' FROM bh_activities a'.($join?' LEFT JOIN bh_organisers o ON o.id=a.organiser_id':'').' WHERE '.bh_listing_external_research_predicate($cols).' ORDER BY CASE WHEN '.$titleExpr.'>? OR ('.$titleExpr.'=? AND a.id>?) THEN 0 ELSE 1 END,'.$titleExpr.',a.id LIMIT '.$limit);
 $query->execute([$title,$title,$id]);$rows=$query->fetchAll(PDO::FETCH_ASSOC);
 $find=$db->prepare("SELECT id,candidate_json,review_status FROM bh_listing_check_findings WHERE check_type='health' AND finding_type='activity_running_status' AND activity_id=? ORDER BY id DESC LIMIT 1");
 $insert=$db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,candidate_json,finding_type,source_url,review_status,checked_at) VALUES('health',?,?,'activity_running_status',?,'new',NOW())");
 $processed=0;$errors=0;$contentObserved=0;$contentChanges=0;$contentErrors=0;$sourceUnverified=0;$outcomes=['unverified'=>0,'recent_or_future_event'=>0,'possible_closure'=>0];
 foreach($rows as $row){
  if($requests >= $budget||microtime(true)+12>$deadline)break;
  $aid=(int)$row['id'];bh_listing_checkpoint($db,'monitor',(string)$row['title'],$aid);
  try{
   $assessment=['assessment'=>'unverified','evidence_quote'=>'','event_date'=>null];$source=null;
   $urls=array_values(array_unique(array_filter([trim((string)($row['website']??'')),trim((string)($row['organiser_website']??''))])));
   // Search if no direct source yields dated evidence; validate every result with the same TLS/SSRF-safe fetcher.
   foreach($urls as $url){
    if($requests >= $budget||microtime(true)+12>$deadline)break;
    $direct=$url===trim((string)($row['website']??''))&&bh_listing_content_source_allowed($url)&&!in_array(strtolower((string)($row['status']??'')),['archived','closed','trash','deleted'],true);
    if(!bh_safe_fetch_url_is_allowed($url)){
     if($direct){try{$sourceUnverified++;bh_listing_content_record($db,$row,$url,[],'unverified');}catch(Throwable $e){$contentErrors++;error_log('Website availability listing '.$aid.': '.$e->getMessage());}}
     continue;
    }
    $requests++;$html=bh_safe_https_fetch($url,524288);
    $result=bh_listing_activity_evidence($html,$row,$now);
    // Reuse the same successful direct fetch; no additional requests or paid services.
    // Existing-content errors do not suppress independent running/closure signals.
    if($direct){
     try{$observed=$result['assessment']==='possible_closure'?[]:bh_listing_content_observation($html,$row,$url,gmdate('c'));if($observed)$contentObserved++;if($html==='')$sourceUnverified++;$contentChanges+=bh_listing_content_record($db,$row,$url,$observed,$html===''?'unverified':'fetched');}
     catch(Throwable $e){$contentErrors++;error_log('Source content observation listing '.$aid.': '.$e->getMessage());}
    }
    if($result['assessment']!=='unverified'){$assessment=$result;$source=$url;break;}
   }
   if($assessment['assessment']==='unverified'&&$requests<$budget&&microtime(true)+12<$deadline){
    $queries=bh_research_build_queries($row);if($queries){
     $requests++;$rss=bh_safe_https_fetch('https://www.bing.com/search?format=rss&q='.rawurlencode($queries[0].' '.$now->format('Y').' sessions events'),524288);
     if($rss!==''&&function_exists('simplexml_load_string')){
      libxml_use_internal_errors(true);$xml=simplexml_load_string($rss,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA);libxml_clear_errors();$attempts=0;
      if($xml&&isset($xml->channel->item))foreach($xml->channel->item as $entry){
       if($attempts>=2||$requests >= $budget||microtime(true)+12>$deadline)break;
       $url=bh_research_search_result_url((string)$entry->link);if($url===null||!bh_safe_fetch_url_is_allowed($url)||in_array($url,$urls,true))continue;
       $requests++;$attempts++;$result=bh_listing_activity_evidence(bh_safe_https_fetch($url,524288),$row,$now);
       if($result['assessment']!=='unverified'){$assessment=$result;$source=$url;break;}
      }
     }
    }
   }
   $outcomes[$assessment['assessment']]++;$processed++;
   // Preserve the review history; only an actual new signal creates a review item.
   if($assessment['assessment']==='unverified')continue;
   $candidate=$assessment+['activity_title'=>$row['title'],'source_url'=>$source,'evidence_note'=>'Evidence only. Absence of recent web activity does not mean a group has stopped. Never archive without admin review.'];
   $find->execute([$aid]);$previous=$find->fetch(PDO::FETCH_ASSOC);
   if($previous){$old=json_decode((string)$previous['candidate_json'],true)?:[];if(($old['assessment']??null)===$assessment['assessment']&&($old['event_date']??null)===$assessment['event_date']&&($old['source_url']??null)===$source)continue;}
   $insert->execute([$aid,json_encode($candidate,JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),$source]);
  }catch(Throwable $e){$errors++;error_log('Activity monitor listing '.$aid.': '.$e->getMessage());}
 }
 $summary=json_encode(['worker'=>'activity_monitor','processed'=>$processed,'errors'=>$errors,'requests'=>$requests,'outcomes'=>$outcomes,'content_observations'=>$contentObserved,'content_changes'=>$contentChanges,'content_errors'=>$contentErrors,'source_fetch_unverified'=>$sourceUnverified]);
 $finish=$db->prepare("UPDATE bh_listing_check_runs SET status='completed',finished_at=NOW(),processed_count=?,error_count=?,summary_json=? WHERE id=?");$finish->execute([$processed,$errors,$summary,$runId]);echo $summary."\n";
}catch(Throwable $e){if($runId){$u=$db->prepare("UPDATE bh_listing_check_runs SET status='failed',finished_at=NOW(),summary_json=? WHERE id=?");$u->execute([json_encode(['worker'=>'activity_monitor','error'=>'Worker failed']),$runId]);}error_log('Activity monitor: '.$e->getMessage());exit(1);}
finally{$db->query("SELECT RELEASE_LOCK('bh_listing_checker_monitor')");}
