<?php
declare(strict_types=1);

/**
 * CLI-only listing-specific web research.
 * Search results are private leads for an administrator, never automatic updates.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/db.php';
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
        'missing_telephone'=>['phone','telephone number'],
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
    $existingSuggestion = $db->prepare("SELECT id FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type='web_research_suggestion' AND candidate_json=? LIMIT 1");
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
            $minimum=min(2,count($words));$chosen=null;$ambiguous=false;
            foreach($xml->channel->item as $entry){
                $resultTitle=trim((string)$entry->title);$resultUrl=trim((string)$entry->link);
                $snippet=trim(preg_replace('/\s+/u',' ',strip_tags((string)$entry->description))??'');
                $haystack=strtolower($resultTitle.' '.$snippet.' '.$resultUrl);
                $matches=count(array_filter($words,static fn($word)=>str_contains($haystack,$word)));
                if($minimum===0||$matches<$minimum)continue;
                if($location!==''&&!str_contains(strtolower($resultTitle.' '.$snippet),strtolower($location)))continue;
                $parts=parse_url($resultUrl);
                if(!is_array($parts)||!in_array(strtolower((string)($parts['scheme']??'')),['http','https'],true)||empty($parts['host'])||isset($parts['user'])||isset($parts['pass']))continue;
                if(preg_match('/(^|\.)bing\.com$/i',(string)$parts['host'])){
                    parse_str((string)($parts['query']??''),$bp);$encoded=(string)($bp['u']??'');
                    if(str_starts_with($encoded,'a1')){$decoded=base64_decode(strtr(substr($encoded,2),'-_','+/'));if(is_string($decoded))$resultUrl=$decoded;}
                }
                $finalParts=parse_url($resultUrl);
                if(!is_array($finalParts)||!in_array(strtolower((string)($finalParts['scheme']??'')),['http','https'],true)||empty($finalParts['host'])||isset($finalParts['user'])||isset($finalParts['pass']))continue;
                $value=bh_lmr_extract_candidate($field,$resultUrl,$snippet);
                if($value===null)continue;
                if($chosen!==null&&$chosen['value']!==$value){$ambiguous=true;break;}
                $chosen=['value'=>$value,'url'=>$resultUrl,'title'=>$resultTitle,'snippet'=>mb_substr($snippet,0,1000)];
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
                    'source_title'=>$chosen['title'],'snippet'=>$chosen['snippet'],
                    'evidence_note'=>'Public search result lead only. Confirm the source belongs to this activity before approval.',
                    'provider'=>'Bing RSS','source_kind'=>'search_result','checked_at'=>gmdate('c')
                ];
                $json=json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
                $existingSuggestion->execute([$activityId,$json]);
                if(!$existingSuggestion->fetchColumn()){$insertSuggestion->execute([$activityId,$json,45,$chosen['url']]);$counts['suggestions']++;}
                $history->execute([$activityId,(int)$item['finding_id'],$field,$query,'candidate_found',$chosen['value'],$chosen['url'],$chosen['snippet']]);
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

/** Extract only one explicit value from a relevant public search result. */
function bh_lmr_extract_candidate(string $field,string $url,string $snippet):?string{
    $text=html_entity_decode($snippet,ENT_QUOTES|ENT_HTML5,'UTF-8');
    if($field==='phone'){
        if(!preg_match_all('/(?:\+44\s?\(?0?\)?|0)(?:[\s().-]*\d){9,10}/',$text,$m))return null;
        $values=array_values(array_unique(array_map('trim',$m[0])));return count($values)===1?$values[0]:null;
    }
    if($field==='contact_email'){
        if(!preg_match_all('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',$text,$m))return null;
        $values=array_values(array_unique(array_filter($m[0],static fn($v)=>filter_var($v,FILTER_VALIDATE_EMAIL))));
        return count($values)===1?$values[0]:null;
    }
    if($field==='facebook_url'||$field==='instagram_url'){
        $domain=$field==='facebook_url'?'facebook.com':'instagram.com';$values=[];
        if(str_contains(strtolower((string)parse_url($url,PHP_URL_HOST)),$domain))$values[]=$url;
        if(preg_match_all('~https?://(?:www\.)?'.preg_quote($domain,'~').'/[^\s<>"\']+~i',$text,$m))$values=array_merge($values,$m[0]);
        $values=array_values(array_unique(array_map(static fn($v)=>rtrim($v,'.,;)'),$values)));
        return count($values)===1?$values[0]:null;
    }
    if($field==='booking_url'){
        return preg_match('/book|booking|timetable|schedule|reserve|classes/i',$url.' '.$text)?$url:null;
    }
    if($field==='website'){
        $scheme=strtolower((string)parse_url($url,PHP_URL_SCHEME));$host=(string)parse_url($url,PHP_URL_HOST);
        return in_array($scheme,['http','https'],true)&&$host!==''?$url:null;
    }
    return null;
}
