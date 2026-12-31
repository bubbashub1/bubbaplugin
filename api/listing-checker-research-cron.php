<?php
declare(strict_types=1);
/**
 * CLI-only missing-information research worker.
 * Bing RSS results and fetched public pages are untrusted evidence. Suggestions
 * are stored for admin review only; this worker never updates listing records.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/db.php';
require_once __DIR__.'/lib/listing-checker-cycle.php';
require_once __DIR__.'/lib/listing-directory-schema.php';
require_once __DIR__.'/lib/safe-fetch.php';
require_once __DIR__.'/lib/research-evidence.php';
require_once __DIR__.'/lib/research-ai.php';
$db=bh_mysql();
$required=['bh_listing_checker_settings','bh_listing_check_runs','bh_listing_check_findings','bh_activities'];
foreach($required as $table){$q=$db->query('SHOW TABLES LIKE '.$db->quote($table));if(!$q->fetchColumn()){fwrite(STDERR,"Required Listing Checker table missing: ".$table."\n");exit(2);}}
$settings=[];foreach($db->query('SELECT setting_key,setting_value FROM bh_listing_checker_settings')->fetchAll(PDO::FETCH_ASSOC) as $r)$settings[$r['setting_key']]=$r['setting_value'];
$get=static fn(string $k,string $d='')=>(string)($settings[$k]??$d);
$aiEnabled=$get('research_ai_enabled','0')==='1';
if($get('research_enabled','0')!=='1'){echo "Missing-information research disabled\n";exit;}
if($get('research_paused','0')==='1'){echo "Missing-information research paused\n";exit;}
$tz=new DateTimeZone($get('timezone','Europe/London'));$now=new DateTimeImmutable('now',$tz);
$days=json_decode($get('active_days','[1,2,3,4,5,6,7]'),true)?:[1,2,3,4,5,6,7];
if(!in_array((int)$now->format('N'),array_map('intval',$days),true)){echo "Not an active day\n";exit;}
$clock=$now->format('H:i');$start=$get('window_start','00:00');$end=$get('window_end','23:59');
if(($start<=$end&&($clock<$start||$clock>$end))||($start>$end&&$clock>$end&&$clock<$start)){echo "Outside run window\n";exit;}
$schema=bh_listing_directory_schema($db);
 if(bh_listing_research_type_issues($schema)){fwrite(STDERR,"Research storage migration is required; daily request and cursor unchanged.\n");exit(2);}
$lock=$db->query("SELECT GET_LOCK('bh_listing_missing_research',0)")->fetchColumn();if((int)$lock!==1){echo "Research worker already running\n";exit;}
$runId=0;
try{
 if(bh_listing_worker_identity_issues($db)){fwrite(STDERR,"Listing Checker blocked: database record IDs are not verified. Requests, cursor and run history unchanged.\n");return;}
 if(!bh_listing_claim_day($db,'research',$now)){echo "Not due or worker disabled/paused\n";return;}
 $settings=bh_listing_worker_settings($db);$get=static fn($k,$d='')=>(string)($settings[$k]??$d);
 if(!function_exists('curl_init')||!function_exists('simplexml_load_string')||!class_exists('DOMDocument'))throw new RuntimeException('PHP cURL and SimpleXML are required.');
 $cols=$db->query('SHOW COLUMNS FROM bh_activities')->fetchAll(PDO::FETCH_COLUMN);
 $orgCols=[];$hasOrg=in_array('organiser_id',$cols,true);
 if($hasOrg){$q=$db->query("SHOW TABLES LIKE 'bh_organisers'");if($q->fetchColumn())$orgCols=$db->query('SHOW COLUMNS FROM bh_organisers')->fetchAll(PDO::FETCH_COLUMN);}
 require_once __DIR__.'/lib/listing-research-targets.php';
 $select=array_merge(['a.id'],bh_listing_research_venue_projection($schema));$fields=['title','description','short_description','category','age_range','website','booking_url','contact_email','contact_phone','facebook_url','instagram_url','town','region','postcode','price_from','price','price_type','is_free'];
 foreach($fields as $f)if(in_array($f,$cols,true))$select[]='a.`'.$f.'`';
 if($hasOrg&&in_array('id',$orgCols,true))foreach(['organisation_name','website','email','phone'] as $f)if(in_array($f,$orgCols,true))$select[]='o.`'.$f.'` AS organiser_'.$f;
 $join=$hasOrg&&in_array('id',$orgCols,true)?' LEFT JOIN bh_organisers o ON o.id=a.organiser_id':'';
 $limit=max(1,min(100,(int)$get('research_batch_size','10')));
 $requestLimit=max(1,min(30,(int)$get('request_limit','30')));
 $runtime=max(30,min(240,(int)$get('max_runtime_seconds','180')));$deadline=microtime(true)+$runtime;
 $titleExpr=in_array('title',$cols,true)?"COALESCE(a.title,'')":"''";
 [$cursorTitle,$cursorId]=bh_listing_cursor($settings,'research');
 $scan=$db->prepare('SELECT '.implode(',',$select).','.$titleExpr.' AS cursor_title FROM bh_activities a'.$join.' WHERE '.bh_listing_external_research_predicate($cols).' ORDER BY CASE WHEN '.$titleExpr.'>? OR ('.$titleExpr.'=? AND a.id>?) THEN 0 ELSE 1 END,'.$titleExpr.',a.id LIMIT '.$limit);
 $scan->execute([$cursorTitle,$cursorTitle,$cursorId]);$rows=$scan->fetchAll(PDO::FETCH_ASSOC);
 // Keep research runs distinct from genuine new-listing discovery in admin history.
 $run=$db->prepare("INSERT INTO bh_listing_check_runs(check_type,status,started_at) VALUES('research','running',NOW())");$run->execute();$runId=(int)$db->lastInsertId();
 $keys=['description'=>['description','short_description'],'website'=>['website','organiser_website'],'booking_url'=>['booking_url'],'contact_email'=>['contact_email','organiser_email'],'contact_phone'=>['contact_phone','organiser_phone'],'age_range'=>['age_range'],'category'=>['category'],'town'=>['town','venue_town'],'postcode'=>['postcode','venue_postcode'],'facebook_url'=>['facebook_url'],'instagram_url'=>['instagram_url']];
 $insert=$db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,term_id,candidate_json,finding_type,confidence,source_url,checked_at,review_status) VALUES('research',?,NULL,?,?,NULL,?,NOW(),?)");
 $find=$db->prepare("SELECT finding_type,review_status,candidate_json FROM bh_listing_check_findings WHERE check_type='research' AND activity_id=? AND ((finding_type='auto_research_suggestions' AND review_status IN('new','follow_up')) OR (finding_type='auto_research_no_suggestions' AND checked_at>=DATE_SUB(NOW(),INTERVAL 7 DAY)))");
 // Health checks the actual session/venue layout; only research price/timetable when it flags a gap.
 $health=$db->prepare("SELECT finding_type FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type IN('missing_price','missing_timetable') AND review_status IN('new','follow_up','correct')");
 $validUkPhone=static function(string $raw): bool{$digits=preg_replace('/\\D+/','',$raw)??'';if(str_starts_with($digits,'0044'))$digits='0'.substr($digits,4);elseif(str_starts_with($digits,'44')&&strlen($digits)>=11)$digits='0'.substr($digits,2);if(strlen($digits)<10||strlen($digits)>11||!preg_match('/^0[1235789]/',$digits)||preg_match('/^(\\d)\\1+$/',$digits))return false;return true;};
 $blockedHosts=['facebook.com','www.facebook.com','m.facebook.com','secure.facebook.com','instagram.com','www.instagram.com','babycentre.co.uk','www.babycentre.co.uk','visitcornwall.com','www.visitcornwall.com','bing.com','www.bing.com','google.com','www.google.com','yell.com','www.yell.com','cylex-uk.co.uk','thomsonlocal.com','192.com','netmums.com','www.netmums.com','tripadvisor.co.uk','www.tripadvisor.co.uk','tripadvisor.com','daynurseries.co.uk','www.daynurseries.co.uk','childcare.co.uk','www.childcare.co.uk','whatson4kids.co.uk','www.whatson4kids.co.uk','mumsnet.com','www.mumsnet.com'];
 $fetch=static fn(string $url,int $cap=1048576): string=>bh_safe_https_fetch($url,$cap);
 $isBlockedHost=static function(string $host)use($blockedHosts):bool{foreach($blockedHosts as $blockedHost){if($host===$blockedHost||str_ends_with($host,'.'.$blockedHost))return true;}return false;};
 $processed=0;$suggestions=0;$requests=0;$searchRequests=0;$pagesFetched=0;$pagesMatched=0;$errors=0;$aiCalls=0;$aiSuggestions=0;$aiErrors=0;
 $aiStatus=!$aiEnabled?'disabled':(bh_research_ai_is_configured()?'ready':'missing_api_key');
 $considered=0;
 foreach($rows as $row){
  if(microtime(true)+12>$deadline||!bh_research_can_search($requests,$requestLimit))break;
  $aid=(int)$row['id'];$title=trim((string)($row['title']??''));
  bh_listing_checkpoint($db,'research',(string)$row['cursor_title'],$aid);$considered++;
  if($title==='')continue;
  try{
   $want=[];
   foreach($keys as $field=>$sources){
    $supported=array_filter($sources,static fn($k)=>array_key_exists($k,$row));if(!$supported)continue;
    $present=false;foreach($supported as $k)if(trim((string)($row[$k]??''))!=='')$present=true;
    if(!$present)$want[]=$field;
   }
   $health->execute([$aid]);$gaps=$health->fetchAll(PDO::FETCH_COLUMN);
   if(in_array('missing_price',$gaps,true)&&array_key_exists('price_from',$row)&&bh_listing_price_missing($row)===true)$want[]='price_from';
   if(in_array('missing_timetable',$gaps,true))$want[]='timetable';
   $find->execute([$aid]);$want=array_values(array_diff($want,bh_listing_research_blocked_fields($find->fetchAll(PDO::FETCH_ASSOC))));
   if(!$want)continue;
   foreach(['town','region','postcode'] as $field)if(trim((string)($row[$field]??''))==='')$row[$field]=$row['venue_'.$field]??'';
   $item=['row'=>$row,'fields'=>$want];
   $queries=bh_research_build_queries($row);if(!$queries)continue;
   if(in_array('price_from',$want,true)||in_array('timetable',$want,true))$queries[0].=' price cost timetable sessions';
   $query=implode(' | ',$queries);$searchEntries=[];$seenSearchUrls=[];$successfulSearch=false;$queriesCompletedForActivity=0;$pagesFetchedForActivity=0;$pagesMatchedForActivity=0;$hadUnusableResults=false;
   foreach($queries as $searchQuery){
    if(!bh_research_can_search($requests,$requestLimit)||microtime(true)+12>$deadline)break;
    $rss='https://www.bing.com/search?format=rss&q='.rawurlencode($searchQuery);
    $xmlText=$fetch($rss,1048576);$requests++;$searchRequests++;if($xmlText==='')continue;
    libxml_use_internal_errors(true);$xml=simplexml_load_string($xmlText,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA);libxml_clear_errors();
    if(!$xml||!isset($xml->channel))continue;$successfulSearch=true;$queriesCompletedForActivity++;
    if(!isset($xml->channel->item))continue;
    foreach($xml->channel->item as $entry){
     $resultUrl=bh_research_search_result_url((string)$entry->link);
     if($resultUrl===null||!bh_safe_fetch_url_is_allowed($resultUrl)||$isBlockedHost(strtolower((string)parse_url($resultUrl,PHP_URL_HOST)))){$hadUnusableResults=true;continue;}
     if(isset($seenSearchUrls[$resultUrl]))continue;
     $seenSearchUrls[$resultUrl]=true;
     $searchEntries[]=['url'=>$resultUrl,'query'=>$searchQuery];
    }
   }
   if(!$successfulSearch){$errors++;continue;}
   $suggested=[];$sources=[];$aiSources=[];$resultCount=0;$aiSuggestionsForActivity=0;$identity=bh_research_identity_tokens($row);
   foreach($searchEntries as $searchResult){if($resultCount>=4||$requests >= $requestLimit||microtime(true)+12>$deadline)break;$source=$searchResult['url'];$resultCount++;$html=$fetch($source);$requests++;if($html==='')continue;$pagesFetched++;$pagesFetchedForActivity++;
    $page=bh_research_extract_page_evidence($html);$pageTitle=$page['title'];$meta=$page['description'];$text=$page['text'];
    $dom=new DOMDocument();@$dom->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);$xp=new DOMXPath($dom);
    $host=strtolower((string)parse_url($source,PHP_URL_HOST));$hostBlocked=$isBlockedHost($host);
    $pageMatches=bh_research_page_matches_identity($pageTitle,$meta,$identity)&&!$hostBlocked;if(!$pageMatches)continue;$pagesMatched++;$pagesMatchedForActivity++;$hostMatches=bh_research_host_matches_identity($host,$identity);
   $propose=static function(string $field,string $value,string $url,string $reason,string $quote='')use(&$suggested,$hostMatches):void{$value=trim($value);if($value===''||isset($suggested[$field]))return;$confidence=bh_research_evidence_confidence($field,$hostMatches);if($confidence===0)return;$suggested[$field]=['value'=>substr($value,0,1200),'source_url'=>$url,'evidence'=>$reason,'evidence_quote'=>substr(trim($quote),0,500),'confidence'=>$confidence,'source_type'=>$hostMatches?'likely_organiser_domain':'matching_third_party_page'];};
    if($hostMatches&&in_array('website',$item['fields'],true))$propose('website','https://'.$host.'/',$source,'Likely organiser domain matched distinctive organisation/activity wording; inspect the linked source before approval.',$pageTitle);
    if($pageMatches&&in_array('description',$item['fields'],true)&&$meta!=='')$propose('description',$meta,$source,'Page metadata description; check that it describes this activity.',$meta);
    if($pageMatches&&in_array('contact_email',$item['fields'],true)&&preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',$text,$m))$propose('contact_email',$m[0],$source,'Email address found in page text.',$m[0]);
    if($pageMatches&&in_array('contact_phone',$item['fields'],true)&&preg_match('/(?:\+44|0044|0)[\d\s().-]{8,16}/',$text,$m)&&$validUkPhone($m[0]))$propose('contact_phone',trim($m[0]),$source,'UK telephone number format validated on a page matching the organisation name.',trim($m[0]));
    if($pageMatches&&in_array('age_range',$item['fields'],true)&&preg_match('/\b(?:babies|baby|toddlers?|children|ages?)\b[^.]{0,70}\b(?:\d{1,2}\s*(?:-|to|–)\s*\d{1,2}\s*(?:months?|years?|yrs?)|under\s*\d{1,2})\b/i',$text,$m))$propose('age_range',$m[0],$source,'Possible age range phrase found in page text.',$m[0]);
    if($hostMatches&&in_array('price_from',$want,true)&&preg_match('/£\s*(\d{1,4}(?:\.\d{2})?)\s*(?:per|a)\s*(?:class|session)\b/iu',$text,$m))$propose('price_from',$m[1],$source,'Explicit per-session/class price on likely organiser website. Confirm it is for this listing.',$m[0]);
    if($hostMatches&&in_array('timetable',$want,true)&&preg_match('/\b(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)s?\s*(?:at|:)?\s*\d{1,2}(?:[:.]\d{2})?\s*(?:am|pm|a\.m\.|p\.m\.)\b/iu',$text,$m))$propose('timetable',$m[0],$source,'Possible session day and time. Confirm weekly recurrence, venue, start and end times before saving in the review queue.',$m[0]);
    if($pageMatches&&(in_array('facebook_url',$item['fields'],true)||in_array('instagram_url',$item['fields'],true)||in_array('booking_url',$item['fields'],true))){
     foreach($xp->query('//a[@href]') as $a){$href=trim((string)$a->getAttribute('href'));$abs=bh_research_normalise_https_link($href,$source);if($abs==='')continue;$host=strtolower((string)parse_url($abs,PHP_URL_HOST));$label=strtolower(trim((string)$a->textContent));
      if(in_array('facebook_url',$item['fields'],true)&&preg_match('/(^|\\.)facebook\\.com$/',$host)&&trim((string)parse_url($abs,PHP_URL_PATH),'/')!==''&&!preg_match('~/(?:login|l\\.php|sharer\\.php|plugins|dialog)(?:/|$)~i',(string)parse_url($abs,PHP_URL_PATH)))$propose('facebook_url',$abs,$source,'Facebook page linked from a page matching the organisation name.',$abs);
      if(in_array('instagram_url',$item['fields'],true)&&preg_match('/(^|\\.)instagram\\.com$/',$host)&&trim((string)parse_url($abs,PHP_URL_PATH),'/')!==''&&!preg_match('~/(?:accounts/login|explore|direct)(?:/|$)~i',(string)parse_url($abs,PHP_URL_PATH)))$propose('instagram_url',$abs,$source,'Instagram profile linked from a page matching the organisation name.',$abs);
      if(in_array('booking_url',$item['fields'],true)&&preg_match('/book|booking|tickets|register|reserve|sign.?up/',$label)&&!$isBlockedHost(strtolower((string)parse_url($abs,PHP_URL_HOST))))$propose('booking_url',$abs,$source,'Booking link found on a page matching the organisation name.',trim($label.' '.$abs));
     }
    }
    $sources[]=['url'=>$source,'title'=>$pageTitle,'snippet'=>substr($meta,0,500),'search_query'=>$searchResult['query'],'identity_match'=>true];
    $aiSources[]=['url'=>$source,'title'=>$pageTitle,'excerpt'=>substr($text,0,3000),'host_matches_identity'=>$hostMatches];
   }
   $aiEligibleFields=array_values(array_diff(array_intersect(['description','age_range','contact_email','contact_phone','category','town','postcode'],$item['fields']),array_keys($suggested)));
   if($aiEnabled && $aiStatus==='ready' && $aiCalls<3 && $aiSources && $aiEligibleFields && $requests<$requestLimit && microtime(true)+18<$deadline){
    $aiCalls++;$requests++;
    try{
     $aiResult=bh_research_ai_analyse($row,$aiEligibleFields,$aiSources);
     foreach($aiResult as $field=>$candidate){
      if(isset($suggested[$field]))continue;
      $sourceIndex=(int)($candidate['source_index']??-1);$aiSource=$aiSources[$sourceIndex]??null;
      if(!is_array($aiSource))continue;
      $aiValue=trim((string)($candidate['value']??''));
      if($field==='contact_email'&&!filter_var($aiValue,FILTER_VALIDATE_EMAIL))continue;
      if($field==='contact_phone'&&!$validUkPhone($aiValue))continue;
      if($field==='postcode'&&!preg_match('/^(?:GIR 0AA|[A-Z]{1,2}[0-9][A-Z0-9]?\\s*[0-9][A-Z]{2})$/i',$aiValue))continue;
      $hostMatches=!empty($aiSource['host_matches_identity']);
      $confidence=bh_research_evidence_confidence((string)$field,$hostMatches);
      if($confidence<1)continue;
      $suggested[$field]=[
       'value'=>substr($aiValue,0,1200),
       'source_url'=>(string)$aiSource['url'],
       'evidence'=>'AI extracted this exact value from the cited page text: '.substr((string)$candidate['evidence_quote'],0,500),
       'confidence'=>$confidence,
       'source_type'=>$hostMatches?'likely_organiser_domain':'matching_third_party_page',
       'evidence_quote'=>substr((string)$candidate['evidence_quote'],0,500),
       'analysis_method'=>'openai_structured_evidence'
      ];
      $aiSuggestions++;$aiSuggestionsForActivity++;
     }
    }catch(Throwable $aiError){$aiErrors++;error_log('Listing Research AI analysis unavailable for activity '.$aid.'. Deterministic evidence extraction will continue.');}
   }
   $unfound=array_values(array_diff($want,array_keys($suggested)));
   // A truncated or failed attempt must not suppress fields for a week.
   if($unfound&&!$hadUnusableResults&&bh_research_attempt_complete($queriesCompletedForActivity,count($queries),count($searchEntries),$pagesFetchedForActivity,$pagesMatchedForActivity)){
    $noResult=['activity_title'=>$title,'missing_fields'=>$unfound,'suggested_fields'=>[],'sources'=>$sources,'search_queries'=>$queries,'evidence_note'=>'No usable suggestions found for these fields during this completed search.'];
    $insert->execute([$aid,json_encode($noResult,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE),'auto_research_no_suggestions',null,'resolved']);
   }
   if(!$suggested){$processed++;continue;}
   $candidate=['activity_title'=>$title,'missing_fields'=>$want,'suggested_fields'=>$suggested,'sources'=>$sources,'search_query'=>$query,'search_queries'=>$queries,'provider'=>$aiSuggestionsForActivity>0?'Bing RSS + public page metadata + OpenAI evidence analysis':'Bing RSS + public page metadata','evidence_note'=>'Automatically collected suggestions from public search results/pages. Values are unverified; inspect each source and approve or edit each field before applying. No listing data was changed.'];
   $json=json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);$sourceUrl=(string)array_values($suggested)[0]['source_url'];
   // Insert rather than overwrite another pending review.
   $insert->execute([$aid,$json,'auto_research_suggestions',$sourceUrl,'new']);
   $suggestions++;$processed++;
  }catch(Throwable $e){$errors++;error_log('Missing-information research activity '.$aid.': '.$e->getMessage());}
 }
 $summary=json_encode(['listings_considered'=>$considered,'processed'=>$processed,'suggestions_saved'=>$suggestions,'external_requests'=>$requests,'search_requests'=>$searchRequests,'pages_fetched'=>$pagesFetched,'pages_matching_identity'=>$pagesMatched,'errors'=>$errors,'ai_enabled'=>$aiEnabled,'ai_status'=>$aiStatus,'ai_calls'=>$aiCalls,'ai_suggestions'=>$aiSuggestions,'ai_errors'=>$aiErrors,'remaining_limit'=>$requestLimit-$requests,'insufficient_research_budget'=>$requestLimit<2]);
 $finish=$db->prepare("UPDATE bh_listing_check_runs SET status='completed',finished_at=NOW(),processed_count=?,error_count=?,summary_json=? WHERE id=?");$finish->execute([$processed,$errors,$summary,$runId]);$stamp=$db->prepare("INSERT INTO bh_listing_checker_settings(setting_key,setting_value) VALUES('research_last_run_at',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");$stamp->execute([$now->format('Y-m-d H:i:s')]);echo $summary."\n";
}catch(Throwable $e){if($runId){$u=$db->prepare("UPDATE bh_listing_check_runs SET status='failed',finished_at=NOW(),summary_json=? WHERE id=?");$u->execute([json_encode(['error'=>$e->getMessage()]),$runId]);}error_log('Missing-information research worker: '.$e->getMessage());fwrite(STDERR,"Research worker failed; see PHP error log\n");exit(1);}
finally{$db->query("SELECT RELEASE_LOCK('bh_listing_missing_research')");}
