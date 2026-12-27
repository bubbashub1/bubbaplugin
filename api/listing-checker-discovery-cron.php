<?php
declare(strict_types=1);
/**
 * CLI-only discovery worker. Uses Bing's public RSS search response; no paid API key.
 * Results are unverified leads for admin review, never new/published listings.
 * Run alongside the health worker from server cron every four hours.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/db.php';
require_once __DIR__.'/lib/safe-fetch.php';
require_once __DIR__.'/lib/discovery.php';
$db=bh_mysql();
$required=['bh_listing_checker_settings','bh_listing_discovery_terms','bh_listing_check_runs','bh_listing_check_findings'];
foreach($required as $table){$q=$db->query('SHOW TABLES LIKE '.$db->quote($table));if(!$q->fetchColumn()){fwrite(STDERR,"Migration required: apply database/listing-checker-schema.sql\n");exit(2);}}
$settings=[];foreach($db->query('SELECT setting_key,setting_value FROM bh_listing_checker_settings')->fetchAll(PDO::FETCH_ASSOC) as $r)$settings[$r['setting_key']]=$r['setting_value'];
$get=static fn($k,$d='')=>(string)($settings[$k]??$d);
if($get('discovery_enabled','0')!=='1'){echo "New listing discovery disabled\n";exit;}
if($get('discovery_paused','0')==='1'){echo "Discovery checks paused\\n";exit;}
$manualRun=$get('discovery_run_now','0')==='1';
$tz=new DateTimeZone($get('timezone','Europe/London'));$now=new DateTimeImmutable('now',$tz);$clock=$now->format('H:i');
$days=json_decode($get('active_days','[1,2,3,4,5,6,7]'),true)?:[1,2,3,4,5,6,7];
if(!in_array((int)$now->format('N'),array_map('intval',$days),true)){echo "Not an active day\n";exit;}
$start=$get('window_start','00:00');$end=$get('window_end','23:59');
if(($start<=$end&&($clock<$start||$clock>$end))||($start>$end&&$clock>$end&&$clock<$start)){echo "Outside run window\n";exit;}
$interval=max(1,min(24,(int)$get('interval_hours','4')));$preferred=$get('preferred_start_time','00:00');
$last=$db->query("SELECT MAX(finished_at) FROM bh_listing_check_runs WHERE check_type='discovery' AND status='completed'")->fetchColumn();
if(!$manualRun&&!$last&&$clock<$preferred){echo "Waiting for preferred first-run time\n";exit;}
if(!$manualRun&&$last&&new DateTimeImmutable((string)$last,$tz)>$now->modify('-'.$interval.' hours')){echo "Not due yet\n";exit;}
$lock=$db->query("SELECT GET_LOCK('bh_listing_checker_discovery',0)")->fetchColumn();if((int)$lock!==1){echo "Discovery worker already running\n";exit;}
$runId=0;
try{
 $run=$db->prepare("INSERT INTO bh_listing_check_runs(check_type,status,started_at) VALUES('discovery','running',NOW())");$run->execute();$runId=(int)$db->lastInsertId();
 if($manualRun){$clear=$db->prepare("INSERT INTO bh_listing_checker_settings(setting_key,setting_value) VALUES(?, '0') ON DUPLICATE KEY UPDATE setting_value='0'");$clear->execute(['discovery_run_now']);}
 $batch=max(1,min(100,(int)$get('batch_size','30')));$requestLimit=max(1,min(200,(int)$get('request_limit','30')));$runtime=max(30,min(600,(int)$get('max_runtime_seconds','240')));$deadline=microtime(true)+$runtime;
 $terms=$db->query("SELECT id,term,term_group,regions_json FROM bh_listing_discovery_terms WHERE enabled=1 ORDER BY COALESCE(last_searched_at,'1970-01-01 00:00:00') ASC,id ASC LIMIT ".$batch)->fetchAll(PDO::FETCH_ASSOC);
 if(!$terms){$summary=json_encode(['processed'=>0,'candidates'=>0,'errors'=>0,'message'=>'No enabled discovery terms']);$u=$db->prepare("UPDATE bh_listing_check_runs SET status='completed',finished_at=NOW(),summary_json=? WHERE id=?");$u->execute([$summary,$runId]);echo $summary."\n";exit;}
 if(!function_exists('curl_init'))throw new RuntimeException('PHP cURL extension is required for discovery searches.');
 if(!function_exists('simplexml_load_string'))throw new RuntimeException('PHP SimpleXML extension is required for discovery searches.');
 $processed=0;$candidates=0;$errors=0;$duplicates=0;$alreadyListed=0;$requestsMade=0;$queriesCompleted=0;$seenThisRun=[];
 $insert=$db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,term_id,candidate_json,finding_type,confidence,source_url,checked_at,review_status) VALUES('discovery',NULL,?,?,?,?,?,NOW(),'new')");
 $existingWebsites=[];
 foreach($db->query("SELECT website FROM bh_activities WHERE website IS NOT NULL AND TRIM(website)<>''")->fetchAll(PDO::FETCH_COLUMN) as $existingWebsite){$existingCanonical=bh_discovery_canonicalize_url((string)$existingWebsite);if($existingCanonical!==null)$existingWebsites[$existingCanonical]=true;}
 $seen=$db->prepare("SELECT id FROM bh_listing_check_findings WHERE check_type='discovery' AND source_url=? LIMIT 1");
 $touch=$db->prepare('UPDATE bh_listing_discovery_terms SET last_searched_at=NOW() WHERE id=?');
 foreach($terms as $term){
  if(microtime(true)>$deadline||$requestsMade>=$requestLimit)break;
  $regions=json_decode((string)$term['regions_json'],true);if(!is_array($regions)||!$regions)$regions=['all'];
  $scope=in_array('all',$regions,true)?'Devon OR Cornwall':implode(' OR ',$regions);
  $queries=bh_discovery_build_queries((string)$term['term'],$scope);
  // Rotate variants across runs so low request limits still explore all query styles.
  $queries=bh_discovery_rotate_queries($queries,$runId+(int)$term['id']);
  $termAttempted=false;
  foreach($queries as $queryIndex=>$query){
   if(microtime(true)>$deadline||$requestsMade>=$requestLimit)break;
   $requestsMade++;$termAttempted=true;
   try{
    $url='https://www.bing.com/search?format=rss&q='.rawurlencode($query);
    // Use the same SSRF-resistant, pinned-IP HTTPS client as Missing-information Research.
    $body=bh_safe_https_fetch($url,2097152);
    if($body==='')throw new RuntimeException('Search provider request failed or returned an empty/non-success response.');
    libxml_use_internal_errors(true);$xml=simplexml_load_string($body,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA);libxml_clear_errors();
    if(!$xml||!isset($xml->channel->item))throw new RuntimeException('Search provider response was not valid RSS.');
    $queriesCompleted++;$count=0;
    foreach($xml->channel->item as $entry){
     if($count>=10)break;
     $title=trim((string)$entry->title);$searchResultUrl=trim((string)$entry->link);$snippet=trim(strip_tags((string)$entry->description));
     if($title===''||$searchResultUrl===''||strlen($searchResultUrl)>1000)continue;
     $source=bh_discovery_unwrap_search_url($searchResultUrl);
     if($source===null)continue;
     $canonicalUrl=bh_discovery_canonicalize_url($source);
     if($canonicalUrl===null||strlen($canonicalUrl)>1000)continue;
     if(isset($existingWebsites[$canonicalUrl])){$alreadyListed++;continue;}
     if(isset($seenThisRun[$canonicalUrl])){$duplicates++;continue;}
     $seen->execute([$canonicalUrl]);if($seen->fetchColumn()){$duplicates++;$seenThisRun[$canonicalUrl]=true;continue;}
     $candidate=['title'=>$title,'snippet'=>substr($snippet,0,1200),'website'=>$source,'canonical_website'=>$canonicalUrl,'search_term'=>(string)$term['term'],'search_query'=>$query,'query_variant'=>$queryIndex+1,'term_group'=>(string)$term['term_group'],'region_scope'=>$scope,'provider'=>'Bing RSS','evidence_note'=>'Search result only. Verify the organiser, current activity, location and dates directly before treating this as a valid listing.'];
     $insert->execute([(int)$term['id'],json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE),'discovery_candidate',45,$canonicalUrl]);
     $seenThisRun[$canonicalUrl]=true;$count++;$candidates++;
    }
   }catch(Throwable $e){$errors++;error_log('Listing discovery term '.(int)$term['id'].' query '.($queryIndex+1).': '.$e->getMessage());}
  }
  if($termAttempted){$touch->execute([(int)$term['id']]);$processed++;}
 }
 $remaining=(int)$db->query('SELECT COUNT(*) FROM bh_listing_discovery_terms WHERE enabled=1')->fetchColumn();
 $summary=json_encode(['processed_terms'=>$processed,'queries_completed'=>$queriesCompleted,'requests_made'=>$requestsMade,'candidates_added'=>$candidates,'already_seen'=>$duplicates,'already_listed'=>$alreadyListed,'errors'=>$errors,'enabled_terms'=>$remaining,'request_limit'=>$requestLimit]);
 $finish=$db->prepare("UPDATE bh_listing_check_runs SET status='completed',finished_at=NOW(),processed_count=?,error_count=?,summary_json=? WHERE id=?");$finish->execute([$processed,$errors,$summary,$runId]);echo $summary."\n";
}catch(Throwable $e){if($runId){$s=$db->prepare("UPDATE bh_listing_check_runs SET status='failed',finished_at=NOW(),summary_json=? WHERE id=?");$s->execute([json_encode(['error'=>$e->getMessage()]),$runId]);}error_log('Listing discovery worker: '.$e->getMessage());fwrite(STDERR,"Discovery worker failed; see PHP error log\n");exit(1);}
finally{$db->query("SELECT RELEASE_LOCK('bh_listing_checker_discovery')");}
