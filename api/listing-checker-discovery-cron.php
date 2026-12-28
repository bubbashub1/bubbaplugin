<?php
declare(strict_types=1);
/**
 * CLI-only discovery worker. Uses Bing's public RSS search response; no paid API key.
 * Results are unverified leads for admin review, never new/published listings.
 * Run alongside the health worker from server cron on a daily schedule.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/db.php';
require_once __DIR__.'/lib/listing-checker-cycle.php';
require_once __DIR__.'/lib/safe-fetch.php';
require_once __DIR__.'/lib/discovery.php';
require_once __DIR__.'/lib/discovery-evidence.php';
require_once __DIR__.'/lib/listing-discovery-identity.php';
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
$lock=$db->query("SELECT GET_LOCK('bh_listing_checker_discovery',0)")->fetchColumn();if((int)$lock!==1){echo "Discovery worker already running\n";exit;}
$runId=0;
try{
 if(!bh_listing_claim_day($db,'discovery',$now)){echo "Not due or worker disabled/paused\n";return;}
 $settings=bh_listing_worker_settings($db);$get=static fn($k,$d='')=>(string)($settings[$k]??$d);
 $manualRun=$get('discovery_run_now','0')==='1';
 $run=$db->prepare("INSERT INTO bh_listing_check_runs(check_type,status,started_at) VALUES('discovery','running',NOW())");$run->execute();$runId=(int)$db->lastInsertId();
 if($manualRun){$clear=$db->prepare("INSERT INTO bh_listing_checker_settings(setting_key,setting_value) VALUES(?, '0') ON DUPLICATE KEY UPDATE setting_value='0'");$clear->execute(['discovery_run_now']);}
 $batch=max(1,min(100,(int)$get('batch_size','30')));$requestBudgets=bh_discovery_request_budgets((int)$get('request_limit','30'));$requestLimit=$requestBudgets['total'];$searchRequestLimit=$requestBudgets['search'];$verificationRequestLimit=$requestBudgets['verification'];$runtime=max(30,min(600,(int)$get('max_runtime_seconds','240')));$deadline=microtime(true)+$runtime;
 $terms=$db->query("SELECT id,term,term_group,regions_json FROM bh_listing_discovery_terms WHERE enabled=1 ORDER BY COALESCE(last_searched_at,'1970-01-01 00:00:00') ASC,id ASC LIMIT ".$batch)->fetchAll(PDO::FETCH_ASSOC);
 if(!$terms){$summary=json_encode(['processed'=>0,'candidates'=>0,'errors'=>0,'message'=>'No enabled discovery terms']);$u=$db->prepare("UPDATE bh_listing_check_runs SET status='completed',finished_at=NOW(),summary_json=? WHERE id=?");$u->execute([$summary,$runId]);echo $summary."\n";exit;}
 if(!function_exists('curl_version'))throw new RuntimeException('PHP cURL extension is required for discovery searches.');
 if(!function_exists('simplexml_load_string'))throw new RuntimeException('PHP SimpleXML extension is required for discovery searches.');
 $processed=0;$candidates=0;$errors=0;$duplicates=0;$archiveSuppressed=0;$possibleDuplicateCandidates=0;$alreadyListed=0;$searchRequestsMade=0;$verificationRequestsMade=0;$verificationFetched=0;$verificationParsed=0;$verificationStrong=0;$verificationPossible=0;$verificationWeak=0;$verificationSkipped=0;$queriesCompleted=0;$seenThisRun=[];
 $insert=$db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,term_id,candidate_json,finding_type,confidence,source_url,checked_at,review_status) VALUES('discovery',NULL,?,?,?,?,?,NOW(),'new')");
 // Build exact identity indexes across the existing directory and every
 // historic finding, not only the last 500. No new archive table is needed.
 $indexSince=(string)$db->query('SELECT NOW()')->fetchColumn();
 $directoryIndex=bh_discovery_directory_index($db,bh_listing_directory_schema($db));
 $archiveIndex=bh_discovery_identity_index();$knownIndex=bh_discovery_identity_index();
 bh_discovery_finding_indexes($db,null,$archiveIndex,$knownIndex);
 // Bounded fuzzy comparisons are only warnings, never automatic exclusions.
 $knownCandidates=[];
 $knownQuery=$db->query("SELECT id,candidate_json,source_url,review_status FROM bh_listing_check_findings WHERE check_type='discovery' AND finding_type='discovery_candidate' AND candidate_json IS NOT NULL ORDER BY id DESC LIMIT 500");
 foreach($knownQuery->fetchAll(PDO::FETCH_ASSOC) as $knownRow){
  $knownCandidate=json_decode((string)$knownRow['candidate_json'],true);
  if(is_array($knownCandidate))$knownCandidates[]=['id'=>(int)$knownRow['id'],'kind'=>$knownRow['review_status']==='rejected'?'archive':'finding','source_url'=>(string)$knownRow['source_url'],'candidate'=>$knownCandidate];
 }
 $touch=$db->prepare('UPDATE bh_listing_discovery_terms SET last_searched_at=NOW() WHERE id=?');
 foreach($terms as $term){
  if(microtime(true)>$deadline||$searchRequestsMade>=$searchRequestLimit)break;
  $regions=json_decode((string)$term['regions_json'],true);if(!is_array($regions)||!$regions)$regions=['all'];
  $scope=in_array('all',$regions,true)?'Devon OR Cornwall':implode(' OR ',$regions);
  $queries=bh_discovery_build_queries((string)$term['term'],$scope);
  // Rotate variants across runs so low request limits still explore all query styles.
  $queries=bh_discovery_rotate_queries($queries,$runId+(int)$term['id']);
  $termAttempted=false;
  foreach($queries as $queryIndex=>$query){
   if(microtime(true)>$deadline||$searchRequestsMade>=$searchRequestLimit)break;
   $searchRequestsMade++;$termAttempted=true;
   try{
    $url='https://www.bing.com/search?format=rss&q='.rawurlencode($query);
    // Use the same SSRF-resistant, pinned-IP HTTPS client as Missing-information Research.
    $body=bh_safe_https_fetch($url,2097152);
    if($body==='')throw new RuntimeException('Search provider request failed or returned an empty/non-success response.');
    libxml_use_internal_errors(true);$xml=simplexml_load_string($body,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA);libxml_clear_errors();
    if(!$xml||!isset($xml->channel->item))throw new RuntimeException('Search provider response was not valid RSS.');
    $queriesCompleted++;$count=0;$verifiedThisQuery=0;
    foreach($xml->channel->item as $entry){
     if($count>=10)break;
     $title=trim((string)$entry->title);$searchResultUrl=trim((string)$entry->link);$snippet=trim(strip_tags((string)$entry->description));
     if($title===''||$searchResultUrl===''||strlen($searchResultUrl)>1000)continue;
     $source=bh_discovery_unwrap_search_url($searchResultUrl);
     if($source===null)continue;
     $canonicalUrl=bh_discovery_canonicalize_url($source);
     if($canonicalUrl===null||strlen($canonicalUrl)>1000)continue;
     $preliminary=['title'=>$title,'snippet'=>substr($snippet,0,1200),'website'=>$source,'canonical_website'=>$canonicalUrl];
     if(bh_discovery_identity_match($archiveIndex,$preliminary,$source)){$archiveSuppressed++;$duplicates++;continue;}
     if(bh_discovery_identity_match($directoryIndex,$preliminary,$source,true)){$alreadyListed++;continue;}
     if(isset($seenThisRun[$canonicalUrl])||bh_discovery_identity_match($knownIndex,$preliminary,$source)){$duplicates++;continue;}
     $verification=['fetch_status'=>'not_checked','checked_at'=>date('c'),'relevance_level'=>'unassessed','relevance_score'=>0,'assessment_note'=>'No website assessment has been completed.'];
     if(!class_exists('DOMDocument')){
      $verification['fetch_status']='parser_unavailable';$verificationSkipped++;
     }elseif(strtolower((string)parse_url($source,PHP_URL_SCHEME))!=='https'){
      $verification['fetch_status']='https_required';$verification['assessment_note']='The result is not HTTPS. The checker does not downgrade to plain HTTP.';$verificationSkipped++;
     }elseif(microtime(true)>$deadline){
      $verification['fetch_status']='runtime_budget_exhausted';$verificationSkipped++;
     }elseif($verificationRequestsMade >= $verificationRequestLimit){
      $verification['fetch_status']='budget_exhausted';$verificationSkipped++;
     }elseif($verifiedThisQuery>=2){
      $verification['fetch_status']='per_query_limit';$verificationSkipped++;
     }elseif(!bh_safe_fetch_url_is_allowed($source)){
      $verification['fetch_status']='url_rejected';$verification['assessment_note']='The URL or its DNS resolution did not pass the public HTTPS safety checks.';$verificationSkipped++;
     }else{
      $pageHtml=bh_safe_https_fetch($source,524288);$verificationRequestsMade++;$verifiedThisQuery++;
      if($pageHtml===''){
       $verification['fetch_status']='fetch_failed';$verification['assessment_note']='The public page could not be fetched safely. Redirects and non-success responses are not followed.';
      }else{
       $verificationFetched++;
       $pageEvidence=bh_discovery_extract_page_evidence($pageHtml);
       if(!$pageEvidence){
        $verification['fetch_status']='no_readable_evidence';$verification['assessment_note']='The page was fetched, but readable page evidence could not be extracted.';
       }else{
        $assessment=bh_discovery_assess_page_evidence((string)$term['term'],is_array($regions)?$regions:[],$pageEvidence);
        $verification=array_merge($verification,[
         'fetch_status'=>'fetched','page_title'=>$pageEvidence['page_title']??'',
         'description'=>$pageEvidence['description']??'',
         'evidence_excerpt'=>substr((string)($pageEvidence['text_excerpt']??''),0,900),
         'schema_types'=>$pageEvidence['schema_types']??[],
         'schema_names'=>$pageEvidence['schema_names']??[],
         'schema_locations'=>$pageEvidence['schema_locations']??[],
         'schema_activities'=>$pageEvidence['schema_activities']??[],
        ],$assessment);
        $verificationParsed++;
        if(($assessment['relevance_level']??'')==='strong')$verificationStrong++;
        elseif(($assessment['relevance_level']??'')==='possible')$verificationPossible++;
        else $verificationWeak++;
       }
      }
     }
     $candidate=['title'=>$title,'snippet'=>substr($snippet,0,1200),'website'=>$source,'canonical_website'=>$canonicalUrl,'search_term'=>(string)$term['term'],'search_query'=>$query,'query_variant'=>$queryIndex+1,'term_group'=>(string)$term['term_group'],'region_scope'=>$scope,'provider'=>'Bing RSS','verification'=>$verification,'evidence_note'=>'Search result only. Website assessment checks public page text and structured data for relevance signals; it does not prove the organiser, current activity, dates or availability.'];
     // The archive may have been updated while the web request was in flight.
     // Share a short lock with the archive/restore endpoint, not the web fetch.
     if(!bh_discovery_identity_lock($db))throw new RuntimeException('Discovery review is busy; try the remaining candidates on a later run.');
     try{
      bh_discovery_finding_indexes($db,$indexSince,$archiveIndex,$knownIndex);
      if(bh_discovery_identity_match($archiveIndex,$candidate,$source)){$archiveSuppressed++;$duplicates++;continue;}
      if(bh_discovery_identity_match($directoryIndex,$candidate,$source,true)){$alreadyListed++;continue;}
      if(bh_discovery_identity_match($knownIndex,$candidate,$source)){$duplicates++;continue;}
      $possibleMatches=[];$matchedKeys=[];
      foreach([$archiveIndex,$directoryIndex,$knownIndex] as $index){
       foreach(bh_discovery_identity_warnings($index,$candidate,$source) as $record){
        $kind=$record['kind'];$key=($kind==='directory'?'directory':'finding').':'.$record['id'];
        if(isset($matchedKeys[$key]))continue;$matchedKeys[$key]=true;
        $possibleMatches[]=['finding_id'=>$kind==='directory'?null:$record['id'],'activity_id'=>$kind==='directory'?$record['id']:null,'kind'=>$kind,'title'=>$record['title'],'source_url'=>$record['source_url'],'reason'=>$record['reason']];
        if(count($possibleMatches)>=3)break 2;
       }
      }
      foreach($knownCandidates as $known){
       if(count($possibleMatches)>=3)break;
       $key='finding:'.$known['id'];if(isset($matchedKeys[$key]))continue;
       $match=bh_discovery_compare_candidates($candidate,$known['candidate']);
       if($match===null)continue;
       $matchedKeys[$key]=true;
       $possibleMatches[]=['finding_id'=>$known['id'],'kind'=>$known['kind'],'title'=>(string)($known['candidate']['title']??'Existing Discovery candidate'),'source_url'=>(string)$known['source_url'],'match_type'=>$match['match_type'],'reason'=>$match['reason'],'similarity'=>$match['similarity']];
      }
      if($possibleMatches){$candidate['possible_duplicates']=$possibleMatches;$possibleDuplicateCandidates++;}
      $insert->execute([(int)$term['id'],json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),'discovery_candidate',45,$canonicalUrl]);
      $findingId=(int)$db->lastInsertId();
      bh_discovery_identity_add($knownIndex,$candidate,['kind'=>'finding','id'=>$findingId,'title'=>$title,'source_url'=>$canonicalUrl]);
      $knownCandidates[]=['id'=>$findingId,'kind'=>'finding','source_url'=>$canonicalUrl,'candidate'=>$candidate];
      $seenThisRun[$canonicalUrl]=true;$count++;$candidates++;
     }finally{bh_discovery_identity_unlock($db);}

    }
   }catch(Throwable $e){$errors++;error_log('Listing discovery term '.(int)$term['id'].' query '.($queryIndex+1).': '.$e->getMessage());}
  }
  if($termAttempted){$touch->execute([(int)$term['id']]);$processed++;}
 }
 $remaining=(int)$db->query('SELECT COUNT(*) FROM bh_listing_discovery_terms WHERE enabled=1')->fetchColumn();
 $summary=json_encode(['processed_terms'=>$processed,'queries_completed'=>$queriesCompleted,'search_requests_made'=>$searchRequestsMade,'verification_requests_made'=>$verificationRequestsMade,'requests_made'=>$searchRequestsMade+$verificationRequestsMade,'pages_fetched'=>$verificationFetched,'pages_with_evidence'=>$verificationParsed,'strong_relevance_signals'=>$verificationStrong,'possible_relevance_signals'=>$verificationPossible,'weak_relevance_signals'=>$verificationWeak,'verification_skipped'=>$verificationSkipped,'verification_per_query_limit'=>2,'candidates_added'=>$candidates,'already_seen'=>$duplicates,'archived_suppressed'=>$archiveSuppressed,'possible_duplicate_candidates'=>$possibleDuplicateCandidates,'already_listed'=>$alreadyListed,'errors'=>$errors,'enabled_terms'=>$remaining,'request_limit'=>$requestLimit]);
 $finish=$db->prepare("UPDATE bh_listing_check_runs SET status='completed',finished_at=NOW(),processed_count=?,error_count=?,summary_json=? WHERE id=?");$finish->execute([$processed,$errors,$summary,$runId]);echo $summary."\n";
}catch(Throwable $e){if($runId){$s=$db->prepare("UPDATE bh_listing_check_runs SET status='failed',finished_at=NOW(),summary_json=? WHERE id=?");$s->execute([json_encode(['error'=>$e->getMessage()]),$runId]);}error_log('Listing discovery worker: '.$e->getMessage());fwrite(STDERR,"Discovery worker failed; see PHP error log\n");exit(1);}
finally{$db->query("SELECT RELEASE_LOCK('bh_listing_checker_discovery')");}
