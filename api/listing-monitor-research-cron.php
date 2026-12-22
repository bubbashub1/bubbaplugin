<?php
declare(strict_types=1);

/**
 * CLI-only listing-specific web research.
 * Search snippets only locate candidate pages; values are extracted from fetched pages.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/listing-monitor-research-rules.php';
require_once __DIR__ . '/listing-monitor-http.php';
require_once __DIR__ . '/listing-monitor-content-rules.php';
$db = bh_mysql();
$required = ['bh_listing_checker_settings','bh_listing_check_findings','bh_listing_monitor_research_history','bh_activities'];
$exists = $db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
foreach ($required as $table) {
    $exists->execute([$table]);
    if (!(int)$exists->fetchColumn()) { fwrite(STDERR, "Listing Monitor research migration required: {$table}\n"); exit(2); }
}
$settings = [];
foreach ($db->query('SELECT setting_key,setting_value FROM bh_listing_checker_settings')->fetchAll(PDO::FETCH_ASSOC) as $row) $settings[$row['setting_key']] = $row['setting_value'];
$get = static fn(string $key,string $default=''): string => (string)($settings[$key] ?? $default);
if ($get('listing_research_enabled','0') !== '1') { echo "Listing web research is disabled.\n"; exit; }
if ($get('listing_research_paused','0') === '1') { echo "Listing web research is paused.\n"; exit; }
$lock = $db->query("SELECT GET_LOCK('bh_listing_monitor_research',0)")->fetchColumn();
if ((int)$lock !== 1) { echo "Listing research worker is already running.\n"; exit; }

try {
    if (!function_exists('curl_init') || !function_exists('simplexml_load_string')) throw new RuntimeException('PHP cURL and SimpleXML extensions are required.');
    $columns = $db->query('SHOW COLUMNS FROM bh_activities')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['id','title'] as $column) if (!in_array($column,$columns,true)) throw new RuntimeException('Required activity field is unavailable: '.$column);

    $fieldMap = [
        'missing_telephone'=>['contact_phone','telephone number'],
        'missing_email'=>['contact_email','email address'],
        'missing_website'=>['website','official website'],
        'missing_facebook'=>['facebook_url','official Facebook page'],
        'missing_instagram'=>['instagram_url','official Instagram page'],
        'missing_booking_link'=>['booking_url','booking or timetable link'],
    ];
    $batch = max(1,min(20,(int)$get('listing_research_batch_size','10')));
    $runtime = max(30,min(240,(int)$get('listing_research_max_runtime_seconds','120')));
    $deadline = microtime(true)+$runtime;
    $locationSql = in_array('town',$columns,true) ? "NULLIF(a.town,'')" : 'NULL';
    if (in_array('region',$columns,true)) $locationSql = "COALESCE({$locationSql},NULLIF(a.region,''))";
    $types = array_keys($fieldMap);
    $sql = "SELECT f.id AS finding_id,f.activity_id,f.finding_type,a.title,{$locationSql} AS location
            FROM bh_listing_check_findings f INNER JOIN bh_activities a ON a.id=f.activity_id
            WHERE f.check_type='health' AND f.review_status IN ('new','follow_up')
              AND f.finding_type IN ('missing_telephone','missing_email','missing_website','missing_facebook','missing_instagram','missing_booking_link')
            ORDER BY f.checked_at ASC,f.id ASC LIMIT {$batch}";
    $items = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $history = $db->prepare('INSERT INTO bh_listing_monitor_research_history(activity_id,finding_id,field_name,search_query,outcome,suggested_value,source_url,evidence) VALUES(?,?,?,?,?,?,?,?)');
    $existingSuggestion = $db->prepare("SELECT id,candidate_json,source_url FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type='web_research_suggestion' AND review_status IN ('new','follow_up') ORDER BY id DESC LIMIT 50");
    $refreshSuggestion = $db->prepare("UPDATE bh_listing_check_findings SET candidate_json=?,confidence=?,source_url=?,checked_at=NOW() WHERE id=?");
    $insertSuggestion = $db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,term_id,candidate_json,finding_type,confidence,source_url,checked_at,review_status) VALUES('health',?,NULL,?,'web_research_suggestion',?,?,NOW(),'new')");
    $researchFields = array_values(array_unique(array_column($fieldMap,0)));
    $researchFields = array_values(array_filter($researchFields,static fn($field)=>in_array($field,$columns,true)));
    $currentValue = $db->prepare('SELECT '.implode(',',$researchFields).' FROM bh_activities WHERE id=?');
    $recentResearch = $db->prepare('SELECT id FROM bh_listing_monitor_research_history WHERE activity_id=? AND field_name=? AND checked_at>DATE_SUB(NOW(),INTERVAL 7 DAY) LIMIT 1');
    $counts = ['processed'=>0,'suggestions'=>0,'no_result'=>0,'ambiguous'=>0,'errors'=>0];

    foreach ($items as $item) {
        if (microtime(true)>=$deadline) break;
        $activityId=(int)$item['activity_id']; $title=trim((string)$item['title']); $location=trim((string)($item['location']??''));
        [$field,$label]=$fieldMap[(string)$item['finding_type']];
        $query='';
        if (!in_array($field,$researchFields,true)) {
            $history->execute([$activityId,(int)$item['finding_id'],$field,'','field_unavailable',null,null,'This database does not contain the expected field; no suggestion was created.']);
            $counts['processed']++;
            continue;
        }
        $recentResearch->execute([$activityId,$field]);
        if ($recentResearch->fetchColumn()) continue;
        try {
            $currentValue->execute([$activityId]); $current=$currentValue->fetch(PDO::FETCH_ASSOC)?:[];
            if (trim((string)($current[$field]??''))!=='') {
                $history->execute([$activityId,(int)$item['finding_id'],$field,'','already_populated',null,null,'Field was populated when research ran; no suggestion was created.']);
                $counts['processed']++; continue;
            }
            $query='"'.$title.'"'.($location!==''?' "'.$location.'"':'').' '.$label.' contact';
            $searchUrl='https://www.bing.com/search?format=rss&q='.rawurlencode($query); $buffer='';
            $ch=curl_init($searchUrl);
            curl_setopt_array($ch,[
                CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>16,
                CURLOPT_USERAGENT=>'BubbaHub-ListingMonitor/1.0 (+https://bubbahub.co.uk)',
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$buffer):int{if(strlen($buffer)+strlen($chunk)>1048576)return 0;$buffer.=$chunk;return strlen($chunk);}
            ]);
            $ok=curl_exec($ch);$http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$error=curl_error($ch);curl_close($ch);
            if($ok!==true||$http<200||$http>=300)throw new RuntimeException('Search provider HTTP '.$http.($error!==''?': '.$error:''));
            libxml_use_internal_errors(true);$xml=simplexml_load_string($buffer,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA);libxml_clear_errors();
            if(!$xml||!isset($xml->channel->item))throw new RuntimeException('Search provider response was not valid RSS.');

            $words=preg_split('/[^a-z0-9]+/i',strtolower($title),-1,PREG_SPLIT_NO_EMPTY)?:[];
            $words=array_values(array_unique(array_filter($words,static fn($w)=>strlen($w)>=3)));
            $minimum=min(2,count($words));$chosen=null;$ambiguous=false;$sourcePagesChecked=0;
            foreach($xml->channel->item as $entry){
                $resultTitle=trim((string)$entry->title);$resultUrl=trim((string)$entry->link);
                $snippet=trim(preg_replace('/\\s+/u',' ',strip_tags((string)$entry->description))??'');
                $haystack=strtolower($resultTitle.' '.$snippet.' '.$resultUrl);
                $matches=count(array_filter($words,static fn($word)=>str_contains($haystack,$word)));
                if($minimum===0||$matches<$minimum)continue;
                if($location!==''&&!str_contains(strtolower($resultTitle.' '.$snippet),strtolower($location)))continue;
                $parts=parse_url($resultUrl);
                if(!is_array($parts)||!in_array(strtolower((string)($parts['scheme']??'')),['http','https'],true)||empty($parts['host'])||isset($parts['user'])||isset($parts['pass']))continue;
                if(preg_match('/(^|\\.)bing\\.com$/i',(string)$parts['host'])){
                    parse_str((string)($parts['query']??''),$bp);$encoded=(string)($bp['u']??'');
                    if(str_starts_with($encoded,'a1')){$decoded=base64_decode(strtr(substr($encoded,2),'-_','+/'));if(is_string($decoded))$resultUrl=$decoded;}
                }
                $finalParts=parse_url($resultUrl);
                if(!is_array($finalParts)||!in_array(strtolower((string)($finalParts['scheme']??'')),['http','https'],true)||empty($finalParts['host'])||isset($finalParts['user'])||isset($finalParts['pass']))continue;
                if($sourcePagesChecked>=5)break;
                $sourcePagesChecked++;
                try{
                    // A search snippet can identify a page to inspect, but never supplies a proposed value.
                    $page=bh_lm_fetch($resultUrl);
                    if((int)$page['status']<200||(int)$page['status']>=300)continue;
                    $pageExtract=bh_lmc_extract_page_fields((string)$page['body'],(string)$page['url']);
                    if(!bh_lmr_matches_activity_identity($title,$location,(string)($pageExtract['page_title']??''),(string)($pageExtract['content_text']??'')))continue;
                    $pageCandidate=bh_lmr_extract_page_candidate($field,(string)$page['url'],(string)$page['body']);
                    if($pageCandidate===null)continue;
                    if($chosen!==null&&$chosen['value']!==$pageCandidate['value']){$ambiguous=true;break;}
                    $chosen=[
                        'value'=>$pageCandidate['value'],'url'=>(string)$page['url'],
                        'title'=>$resultTitle,'snippet'=>mb_substr($snippet,0,1000),
                        'evidence'=>$pageCandidate['evidence'],'page_title'=>$pageCandidate['page_title']
                    ];
                }catch(Throwable $sourceError){
                    // One inaccessible result does not stop checking other bounded candidates.
                    continue;
                }
            }
            if($ambiguous){
                $history->execute([$activityId,(int)$item['finding_id'],$field,$query,'ambiguous',null,null,'Search results returned conflicting values. No suggestion was created.']);
                $counts['ambiguous']++;
            }elseif($chosen===null){
                $history->execute([$activityId,(int)$item['finding_id'],$field,$query,'no_result',null,null,'No sufficiently relevant result contained a usable value. No suggestion was created.']);
                $counts['no_result']++;
            }else{
                $candidate=[
                    $field=>$chosen['value'],'research_field'=>$field,'research_query'=>$query,
                    'source_title'=>$chosen['title'],'source_page_title'=>$chosen['page_title'],
                    'snippet'=>$chosen['snippet'],'evidence_excerpt'=>$chosen['evidence'],
                    'evidence_note'=>'Value extracted from the fetched source page after checking activity name and locality signals. Confirm the source is organisation-controlled before approval.',
                    'identity_match'=>($location!==''?'page_name_and_locality':'page_name_only'),'provider'=>'Bing RSS',
                    'source_kind'=>'fetched_source_page','checked_at'=>gmdate('c')
                ];
                $json=json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
                $existingSuggestion->execute([$activityId]);
                $existingId=0;
                foreach($existingSuggestion->fetchAll(PDO::FETCH_ASSOC) as $existingRow){
                    $saved=json_decode((string)$existingRow['candidate_json'],true);
                    if(is_array($saved)
                        && (string)($saved['research_field']??'')===$field
                        && (string)($existingRow['source_url']??'')===$chosen['url']
                        && (string)($saved[$field]??'')===$chosen['value']){
                        $existingId=(int)$existingRow['id'];break;
                    }
                }
                if($existingId>0){$refreshSuggestion->execute([$json,70,$chosen['url'],$existingId]);}
                else{$insertSuggestion->execute([$activityId,$json,70,$chosen['url']]);$counts['suggestions']++;}
                $history->execute([$activityId,(int)$item['finding_id'],$field,$query,'candidate_found',$chosen['value'],$chosen['url'],$chosen['evidence']]);
            }
            $counts['processed']++;
        }catch(Throwable $e){
            $history->execute([$activityId,(int)$item['finding_id'],$field,$query,'error',null,null,mb_substr($e->getMessage(),0,1000)]);
            $counts['errors']++;error_log('Listing Monitor research for activity '.$activityId.': '.$e->getMessage());
        }
    }
    echo json_encode($counts,JSON_UNESCAPED_SLASHES)."\n";
}catch(Throwable $e){
    error_log('Listing Monitor research worker: '.$e->getMessage());fwrite(STDERR,"Listing research worker failed; see PHP error log.\n");exit(1);
}finally{$db->query("SELECT RELEASE_LOCK('bh_listing_monitor_research')");}
