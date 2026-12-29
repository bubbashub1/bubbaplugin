<?php
declare(strict_types=1);
require_once __DIR__.'/listing-review-version.php';
require_once __DIR__.'/research-evidence.php';
require_once __DIR__.'/listing-directory-write.php';

/** Changed populated values have a separate, narrower approval allowlist. */
function bh_listing_content_apply_fields(): array {
    return ['contact_email','contact_phone','facebook_url','instagram_url','booking_url','price_from'];
}

/** A populated price is replaceable only for an explicitly per-session, paid listing,
 * with an unqualified, exact GBP statement. Free, family, block and unknown units stay manual. */
function bh_listing_simple_price_change(array $activity,string $value,string $quote): bool {
    if(($activity['pricing_unit']??null)!=='per_session'||!array_key_exists('is_free',$activity)||(int)$activity['is_free']!==0||
       (int)($activity['price_per_family']??0)!==0||(!empty($activity['block_length_weeks']))||
       (isset($activity['price_per_session'])&&(int)$activity['price_per_session']!==1)||
       !is_numeric($activity['price_from']??null)||(float)$activity['price_from']<=0||(float)$value<=0)return false;
    if(!preg_match('/^\s*£\s*(\d{1,4}(?:\.\d{1,2})?)\s*(?:per|a)\s*(?:class|session)\s*[.!]?\s*$/iuD',$quote,$m))return false;
    return bh_listing_content_key('price_from',$m[1])===bh_listing_content_key('price_from',$value);
}

/** Never change a headline price while a session or booking has its own price.
 * Lock concrete related rows on approval; incomplete schemas remain review-only. */
function bh_listing_content_price_guard(PDO $db,int $aid,bool $lock=false): void {
    $schema=bh_listing_directory_schema($db);
    $vc=bh_listing_schema_columns($schema,'bh_venues');$sc=bh_listing_schema_columns($schema,'bh_activity_schedules');$lc=bh_listing_schema_columns($schema,'bh_sessions');
    $query=function(string $table,string $sql)use($db,$aid,$lock):void{
        if($lock)bh_listing_require_transactional($db,[$table]);
        $q=$db->prepare($sql.($lock?' FOR UPDATE':''));$q->execute([$aid]);
        if($q->fetchColumn()!==false)throw new DomainException('A session or booking has separate pricing. Review all pricing in Activity Manager.');
    };
    if($schema['bh_activity_schedules']['exists']){
        if(!bh_listing_schema_has($sc,['activity_id','venue_id','price']))throw new DomainException('Modern timetable pricing cannot be safely checked.');
        $query('bh_activity_schedules','SELECT price FROM bh_activity_schedules WHERE activity_id=? AND price IS NOT NULL');
    }
    if($schema['bh_sessions']['exists']){
        if(!bh_listing_schema_has($lc,['venue_id','price'])||!bh_listing_schema_has($vc,['id','activity_id']))throw new DomainException('Legacy timetable pricing cannot be safely checked.');
        if($lock)bh_listing_require_transactional($db,['bh_venues']);
        $query('bh_sessions','SELECT s.price FROM bh_sessions s INNER JOIN bh_venues v ON v.id=s.venue_id WHERE v.activity_id=? AND s.price IS NOT NULL');
    }
    $q=$db->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bh_booking_slots'");$bc=$q->fetchAll(PDO::FETCH_COLUMN);
    if($bc){
        if(!bh_listing_schema_has($bc,['activity_id','price']))throw new DomainException('Booking pricing cannot be safely checked.');
        $query('bh_booking_slots','SELECT price FROM bh_booking_slots WHERE activity_id=? AND price IS NOT NULL');
    }
}

/** Only a listing's saved website, never a search result or linked shared organiser site. */
function bh_listing_content_source_allowed(string $url): bool {
    $parts=parse_url($url);
    if(strlen($url)>1000||!is_array($parts)||strtolower((string)($parts['scheme']??''))!=='https'||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||isset($parts['fragment'])||(isset($parts['port'])&&(int)$parts['port']!==443)||!filter_var($url,FILTER_VALIDATE_URL))return false;
    $host=strtolower(rtrim((string)$parts['host'],'.'));
    foreach(['facebook.com','instagram.com','bing.com','google.com','google.co.uk','bubbahub.co.uk','yell.com','cylex-uk.co.uk','thomsonlocal.com','192.com','netmums.com','mumsnet.com','tripadvisor.co.uk','tripadvisor.com','daynurseries.co.uk','childcare.co.uk','whatson4kids.co.uk','babycentre.co.uk','visitcornwall.com'] as $blocked)if($host===$blocked||str_ends_with($host,'.'.$blocked))return false;
    return str_contains($host,'.')&&!filter_var($host,FILTER_VALIDATE_IP)&&!preg_match('/(?:^|\.)(?:localhost|local|internal)$/iD',$host);
}

function bh_listing_content_key(string $field,string $value): string {
    $value=trim($value);
    if($field==='contact_phone'){
        $digits=preg_replace('/\D/','',$value)??'';
        if(str_starts_with($digits,'0044'))$digits='0'.ltrim(substr($digits,4),'0');
        elseif(str_starts_with($digits,'44'))$digits='0'.ltrim(substr($digits,2),'0');
        return $digits;
    }
    if($field==='contact_email')return strtolower($value);
    if($field==='price_from'&&is_numeric($value))return number_format((float)$value,2,'.','');
    if(in_array($field,['facebook_url','instagram_url','booking_url'],true)){
        $p=parse_url($value);if(!is_array($p)||empty($p['host']))return $value;
        $host=strtolower((string)$p['host']);if(in_array($field,['facebook_url','instagram_url'],true))$host=preg_replace('/^www\./','',$host)??$host;
        return $host.(isset($p['port'])&&(int)$p['port']!==443?':'.$p['port']:'').rtrim((string)($p['path']??''),'/').(isset($p['query'])?'?'.$p['query']:'');
    }
    return strtolower(trim(preg_replace('/\s+/u',' ',$value)??$value));
}

function bh_listing_content_valid_phone(string $value): bool {
    $digits=bh_listing_content_key('contact_phone',$value);
    return preg_match('/^0[1235789]\d{8,9}$/D',$digits)===1&&!preg_match('/^(\d)\1+$/D',$digits);
}

/** A named, saved source is only a lead. Require page identity and locality (if known). */
function bh_listing_content_identity(array $page,array $row,string $source): bool {
    $tokens=bh_research_identity_tokens(['title'=>$row['title']??'']);
    if(!bh_research_page_matches_identity($page['title'],$page['description'],$tokens))return false;
    $haystack=strtolower(preg_replace('/[^\pL\pN]+/u',' ',$page['title'].' '.$page['description'].' '.$page['text'])??'');
    $locality=trim((string)($row['town']??''));
    if($locality==='')$locality=trim((string)($row['venue_town']??''));
    if($locality==='')$locality=trim((string)($row['region']??''));
    if($locality==='')$locality=trim((string)($row['venue_region']??''));
    $locality=strtolower(trim(preg_replace('/[^\pL\pN]+/u',' ',$locality)??''));
    if($locality!=='')return str_contains(' '.$haystack.' ',' '.$locality.' ');
    // Without locality, demand a matching distinctive domain label as a second signal.
    return bh_research_host_matches_identity((string)parse_url($source,PHP_URL_HOST),$tokens);
}

/** Extract only unambiguous visible contact/link values and explicit price/timetable phrases.
 * No fetches, no source control claims and no automatic deletion on absent information.
 */
function bh_listing_content_observation(string $html,array $row,string $source,string $observedAt): array {
    if(in_array(strtolower((string)($row['status']??'')),['archived','closed','trash','deleted'],true)||$html===''||!class_exists('DOMDocument')||trim((string)($row['website']??''))!==$source||!bh_listing_content_source_allowed($source))return [];
    $page=bh_research_extract_page_evidence($html);
    if(!bh_listing_content_identity($page,$row,$source))return [];
    $values=[];
    $add=static function(string $field,string $value,string $quote)use(&$values,$observedAt):void{
        $value=trim($value);$quote=trim($quote);if($value===''||$quote===''||strlen($value)>500||strlen($quote)>1000)return;
        if(in_array($field,bh_listing_content_apply_fields(),true)){
            try{$value=bh_listing_approval_value($field,$value);}catch(InvalidArgumentException $e){return;}
        }
        $key=bh_listing_content_key($field,$value);if($key==='')return;
        $values[$field][$key]??=['value'=>$value,'evidence_quote'=>$quote,'observed_at'=>$observedAt];
    };
    $dom=new DOMDocument();@$dom->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);$xp=new DOMXPath($dom);
    foreach($xp->query('//script|//style|//noscript|//svg|//nav|//footer|//header|//aside|//form|//*[@hidden]|//*[@aria-hidden="true"]')?:[] as $node)if($node->parentNode)$node->parentNode->removeChild($node);
    // Separate block text so digits/addresses from adjacent nodes do not merge.
    $blocks=[];
    foreach($xp->query('//p|//li|//address|//td|//h1|//h2|//h3|//div[not(descendant::p or descendant::div or descendant::li or descendant::address or descendant::td)]')?:[] as $node){
        $block=trim(preg_replace('/\s+/u',' ',(string)$node->textContent)??'');
        if($block!==''&&strlen($block)<=1000)$blocks[]=$block;
        if(count($blocks)>=300)break;
    }
    if($page['description']!==''&&strlen($page['description'])<=500)$add('description',$page['description'],$page['description']);
    foreach(array_unique($blocks) as $block){
        if(preg_match_all('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',$block,$matches))foreach($matches[0] as $mail)$add('contact_email',$mail,$block);
        if(preg_match_all('/(?<!\d)(?:\+44|0044|0)[\d ().-]{8,19}(?!\d)/',$block,$matches))foreach($matches[0] as $phone)if(bh_listing_content_valid_phone(trim($phone)))$add('contact_phone',$phone,$block);
        // Price and timetable retain the complete short context and are never auto-applied here.
        if(preg_match_all('/£\s*(\d{1,4}(?:\.\d{1,2})?)\s*(?:per|a)\s*(?:class|session)\b/iu',$block,$matches,PREG_SET_ORDER))foreach($matches as $m)$add('price_from',$m[1],$block);
        if(preg_match('/\b(?:Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)s?\s*(?:at|:)?\s*\d{1,2}(?:[:.]\d{2})?\s*(?:am|pm|a\.m\.|p\.m\.)\b/iu',$block))$add('timetable',$block,$block);
        if(preg_match('/\b(?:opening hours|opening times|open from)\b/i',$block)&&preg_match('/\b\d{1,2}(?::\d{2})?\s*(?:am|pm)\b/i',$block))$add('opening_hours',$block,$block);
    }
    foreach($xp->query('//a[@href]')?:[] as $a){
        $href=bh_research_normalise_https_link((string)$a->getAttribute('href'),$source);if($href==='')continue;
        $host=strtolower((string)parse_url($href,PHP_URL_HOST));$path=(string)parse_url($href,PHP_URL_PATH);$label=trim((string)$a->textContent);
        $quote=trim($label.' '.$href);
        if(in_array($host,['facebook.com','www.facebook.com','m.facebook.com'],true)&&preg_match('~^/[a-z0-9.\-]+/?$~iD',$path)&&!preg_match('~^/(?:login|share|sharer\.php|home\.php|watch|reels|groups|events|marketplace|help|l\.php|profile\.php)/?$~iD',$path))$add('facebook_url',$href,$quote);
        elseif(in_array($host,['instagram.com','www.instagram.com'],true)&&preg_match('~^/[a-z0-9_.]+/?$~iD',$path)&&!preg_match('~^/(?:accounts|explore|direct|p|reels?|stories|about)/?$~iD',$path))$add('instagram_url',$href,$quote);
        elseif(preg_match('/^(?:book(?:ing)?(?: now| online| a (?:class|session)| your (?:class|session))?|register(?: now)?|reserve(?: now)?|buy tickets)$/iD',$label)&&bh_listing_content_source_allowed($href))$add('booking_url',$href,$quote);
    }
    $fields=[];
    // More than one distinct candidate for a field is ambiguous; do not choose one.
    foreach($values as $field=>$options)if(count($options)===1)$fields[$field]=reset($options);
    return $fields;
}

/** Compare observed values to the live listing and previous successful values. */
function bh_listing_content_candidates(array $activity,string $source,array $observed,array $previous): array {
    $changes=[];
    foreach($observed as $field=>$value){
        if(!is_string($value['value']??null)||trim($value['value'])===''||empty($value['evidence_quote']))continue;
        $proposed=$value['value'];$key=bh_listing_content_key($field,$proposed);
        $prior=$previous[$field]['value']??null;
        $sourceChanged=is_string($prior)&&bh_listing_content_key($field,$prior)!==$key;
        $current=$activity[$field]??null;
        $hasCurrent=is_scalar($current)&&trim((string)$current)!=='';
        if(in_array($field,['timetable','opening_hours','description'],true)){
            // Timetables belong to session records. Only flag a clear source change, never infer ownership/recurrence.
            if(!$sourceChanged)continue;
            if($field!=='description')$current=null;
            elseif(!$hasCurrent||bh_listing_content_key($field,(string)$current)===$key)continue;
        }elseif(!$hasCurrent||bh_listing_content_key($field,(string)$current)===$key)continue;
        $changes[$field]=['schema_version'=>1,'kind'=>'source_content_change','field'=>$field,'activity_title'=>(string)$activity['title'],'current_value'=>$current===null?null:(string)$current,'proposed_value'=>$proposed,'previous_observed_value'=>$prior,'previous_observed_at'=>$previous[$field]['observed_at']??null,'source_url'=>$source,'source_type'=>'saved_listing_website','source_changed'=>$sourceChanged,'evidence_quote'=>$value['evidence_quote'],'observed_at'=>$value['observed_at'],'confidence_reason'=>'Saved website matched the activity name and available locality (or distinctive domain). Confirm the source belongs to this activity.','manual_only'=>!in_array($field,bh_listing_content_apply_fields(),true)||($field==='price_from'&&!bh_listing_simple_price_change($activity,$proposed,$value['evidence_quote'])),'evidence_note'=>'No directory fields were changed by the monitor. An administrator must verify the evidence.'];
    }
    return $changes;
}

/** Snapshot and review findings share the current table. One latest snapshot per exact source. */
function bh_listing_content_record(PDO $db,array $scanned,string $source,array $observed,?string $fetchStatus=null): int {
    if(!$observed&&$fetchStatus===null)return 0;
    if(!bh_listing_content_source_allowed($source)||($fetchStatus!==null&&!in_array($fetchStatus,['fetched','unverified'],true))||($fetchStatus==='unverified'&&$observed))return 0;
    $aid=(int)$scanned['id'];$db->beginTransaction();
    try{
        bh_listing_require_transactional($db,['bh_activities','bh_listing_check_findings']);
        $q=$db->prepare('SELECT * FROM bh_activities WHERE id=? FOR UPDATE');$q->execute([$aid]);$activity=$q->fetch(PDO::FETCH_ASSOC);
        if(!$activity||in_array(strtolower((string)($activity['status']??'')),['archived','closed','trash','deleted'],true)||trim((string)($activity['website']??''))!==$source||(string)$activity['title']!==(string)$scanned['title']){$db->rollBack();return 0;}
        foreach(['town','region','postcode'] as $f)if(array_key_exists($f,$scanned)&&array_key_exists($f,$activity)&&(string)$scanned[$f]!== (string)$activity[$f]){$db->rollBack();return 0;}
        $q=$db->prepare("SELECT id,candidate_json,review_status FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type='source_content_observation' AND BINARY source_url=BINARY ? ORDER BY id DESC LIMIT 1 FOR UPDATE");$q->execute([$aid,$source]);$snapshot=$q->fetch(PDO::FETCH_ASSOC);
        $prior=$snapshot?json_decode((string)$snapshot['candidate_json'],true,512,JSON_THROW_ON_ERROR):[];
        $previous=($prior['source_url']??null)===$source?(array)($prior['fields']??[]):[];
        // Repeated checks refresh only extracted fields. Unknown fields do not erase their last known observation.
        $next=($prior['source_url']??null)===$source?$prior:[];
        $next['schema_version']=1;$next['source_url']=$source;$next['fields']=array_replace($previous,$observed);
        $attemptAt=gmdate('c');
        if($fetchStatus!==null){
            $next['last_attempt_at']=$attemptAt;$next['last_fetch_status']=$fetchStatus;
            $next['consecutive_unverified']=$fetchStatus==='unverified'?min(1000000,(int)($next['consecutive_unverified']??0)+1):0;
            if($fetchStatus==='fetched')$next['last_successful_fetch_at']=$attemptAt;
        }
        $changes=bh_listing_content_candidates($activity,$source,$observed,$previous);
        $q=$db->prepare("SELECT id,candidate_json,review_status FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type='source_content_change' AND BINARY source_url=BINARY ? ORDER BY id DESC FOR UPDATE");$q->execute([$aid,$source]);$latest=[];$pending=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$c=json_decode((string)$row['candidate_json'],true,512,JSON_THROW_ON_ERROR);if(($c['source_url']??null)!==$source||!is_string($c['field']??null))continue;$field=$c['field'];$row['candidate']=$c;$latest[$field]??=$row;if(in_array($row['review_status'],['new','follow_up'],true))$pending[$field][]=$row;}
        $json=static fn(array $data):string=>json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
        $insert=$db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,candidate_json,finding_type,source_url,review_status,checked_at) VALUES('health',?,?,?,?,?,NOW())");
        $resolve=$db->prepare("UPDATE bh_listing_check_findings SET candidate_json=?,review_status='resolved',reviewed_at=NOW() WHERE id=? AND review_status IN('new','follow_up')");
        $created=0;
        foreach($observed as $field=>$value){
            $candidate=$changes[$field]??null;$match=false;
            $last=$latest[$field]??null;$lastCandidate=$last['candidate']??[];
            if($candidate&&$last&&($lastCandidate['current_value']??null)===$candidate['current_value']&&bh_listing_content_key($field,(string)($lastCandidate['proposed_value']??''))===bh_listing_content_key($field,$candidate['proposed_value'])&&$last['review_status']!=='resolved')$match=true;
            foreach($pending[$field]??[] as $old){
                $oldCandidate=$old['candidate'];
                // For a timetable an unchanged repeat has no new comparison candidate; keep its pending finding.
                $stillObserved=bh_listing_content_key($field,(string)$oldCandidate['proposed_value'])===bh_listing_content_key($field,$value['value']);
                if($stillObserved&&(in_array($field,['timetable','opening_hours','description'],true)||($candidate&&($oldCandidate['current_value']??null)===$candidate['current_value']))&&(!$last||$old['id']===$last['id']))continue;
                $oldCandidate['resolution_note']='A later successful source observation or listing edit superseded this pending finding.';$resolve->execute([$json($oldCandidate),$old['id']]);
            }
            if($candidate&&!$match){$insert->execute([$aid,$json($candidate),'source_content_change',$source,'new']);$created++;}
        }
        // Availability is a different, non-closure signal. Two unsuccessful checks merit a warning,
        // but never a field deletion or a closed-listing decision. A successful fetch clears only pending warnings.
        if($fetchStatus!==null){
            $q=$db->prepare("SELECT id,candidate_json FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type='source_availability_warning' AND BINARY source_url=BINARY ? AND review_status IN('new','follow_up') FOR UPDATE");$q->execute([$aid,$source]);$warnings=$q->fetchAll(PDO::FETCH_ASSOC);
            if($fetchStatus==='unverified'&&$next['consecutive_unverified']===2&&!$warnings){
                $warning=['assessment'=>'source_unavailable_to_checker','activity_title'=>$activity['title'],'source_url'=>$source,'observed_at'=>$attemptAt,'evidence_note'=>'Two consecutive checks could not obtain a safe successful HTTPS response. This could be temporary, bot restrictions, network failure or an inaccessible address. It is not evidence of closure or changed content. Check the link manually.'];
                $insert->execute([$aid,$json($warning),'source_availability_warning',$source,'new']);
            }elseif($fetchStatus==='fetched')foreach($warnings as $warning){$w=json_decode((string)$warning['candidate_json'],true,512,JSON_THROW_ON_ERROR);$w['resolution_note']='A later request obtained a successful response; no conclusion about listing content or running status.';$resolve->execute([$json($w),$warning['id']]);}
        }
        if($snapshot&&($prior['source_url']??null)===$source){$q=$db->prepare('UPDATE bh_listing_check_findings SET candidate_json=?,checked_at=NOW() WHERE id=?');$q->execute([$json($next),$snapshot['id']]);}
        else $insert->execute([$aid,$json($next),'source_content_observation',$source,'resolved']);
        $db->commit();return $created;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/** Only a direct activity field, unchanged since the reviewed evidence, may be replaced. */
function bh_listing_content_approval_plan(array $activity,array $candidate): array {
    $field=$candidate['field']??null;
    if(!is_string($field)||!in_array($field,bh_listing_content_apply_fields(),true)||($candidate['manual_only']??true)!==false||($candidate['kind']??null)!=='source_content_change')throw new InvalidArgumentException('This field requires manual review in Activity Manager.');
    if(in_array(strtolower((string)($activity['status']??'')),['archived','closed','trash','deleted'],true))throw new DomainException('This listing is archived; manage it manually.');
    if(!array_key_exists($field,$activity)||!is_string($candidate['current_value']??null)||trim($candidate['current_value'])===''||(string)$activity[$field]!==$candidate['current_value']||trim((string)($activity['website']??''))!==($candidate['source_url']??null)||(string)($activity['title']??'')!==($candidate['activity_title']??null))throw new DomainException('Listing value, name or source changed. Recheck the listing before approval.');
    if(empty($candidate['evidence_quote'])||!bh_listing_content_source_allowed($candidate['source_url']))throw new DomainException('Source evidence is unavailable.');
    $value=bh_listing_approval_value($field,$candidate['proposed_value']??null);
    if($field==='price_from'&&!bh_listing_simple_price_change($activity,$value,(string)$candidate['evidence_quote']))throw new DomainException('Price basis or evidence is ambiguous; review in Activity Manager.');
    if($field==='contact_phone'&&!bh_listing_content_valid_phone($value))throw new InvalidArgumentException('Invalid telephone number.');
    if(bh_listing_content_key($field,$value)===bh_listing_content_key($field,(string)$activity[$field]))throw new DomainException('The listing already contains this value.');
    return ['field'=>$field,'value'=>$value,'old_value'=>(string)$activity[$field]];
}

/** Explicit admin action only. Activity row first, then finding row, matching monitor lock order. */
function bh_listing_content_approve(PDO $db,int $id,bool $confirmed,string $reviewer,mixed $reviewVersion): array {
    if(!$confirmed||$id<1)throw new InvalidArgumentException('Confirm the specific replacement before applying.');
    $q=$db->prepare("SELECT activity_id FROM bh_listing_check_findings WHERE id=? AND check_type='health' AND finding_type='source_content_change'");$q->execute([$id]);$aid=(int)$q->fetchColumn();
    if($aid<1)throw new DomainException('Content change finding not found.');
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$db->beginTransaction();
    try{
        bh_listing_require_transactional($db,['bh_activities','bh_listing_check_findings']);
        $q=$db->prepare('SELECT * FROM bh_activities WHERE id=? FOR UPDATE');$q->execute([$aid]);$activity=$q->fetch(PDO::FETCH_ASSOC);
        $q=$db->prepare("SELECT candidate_json,review_status FROM bh_listing_check_findings WHERE id=? AND activity_id=? AND check_type='health' AND finding_type='source_content_change' FOR UPDATE");$q->execute([$id,$aid]);$finding=$q->fetch(PDO::FETCH_ASSOC);
        if(!$activity||!$finding||!in_array($finding['review_status'],['new','follow_up'],true))throw new DomainException('This change is no longer awaiting review.');
        bh_listing_require_review_version($finding,$reviewVersion);
        $candidate=json_decode((string)$finding['candidate_json'],true,512,JSON_THROW_ON_ERROR);
        $update=bh_listing_content_approval_plan($activity,$candidate);$field=$update['field'];
        if($field==='price_from')bh_listing_content_price_guard($db,$aid,true);
        $q=$db->prepare("SELECT candidate_json FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type='source_content_observation' AND BINARY source_url=BINARY ? ORDER BY id DESC LIMIT 1 FOR UPDATE");$q->execute([$aid,$candidate['source_url']]);$raw=$q->fetchColumn();
        $snapshot=$raw?json_decode((string)$raw,true,512,JSON_THROW_ON_ERROR):[];
        if(($snapshot['source_url']??null)!==$candidate['source_url']||bh_listing_content_key($field,(string)($snapshot['fields'][$field]['value']??''))!==bh_listing_content_key($field,$update['value']))throw new DomainException('The most recent source observation no longer supports this replacement.');
        // The field comes exclusively from the narrower server-side allowlist checked above.
        $q=$db->prepare('UPDATE bh_activities SET `'.$field.'`=? WHERE id=?');$q->execute([$update['value'],$aid]);
        if($q->rowCount()!==1)throw new DomainException('The replacement could not be saved. Refresh the listing.');
        $candidate['applied_fields'][$field]=['old_value'=>$update['old_value'],'value'=>$update['value'],'target_label'=>'Activity #'.$aid,'applied_at'=>gmdate('c'),'reviewer'=>substr($reviewer,0,190)];
        $q=$db->prepare("UPDATE bh_listing_check_findings SET candidate_json=?,review_status='approved',reviewed_at=NOW() WHERE id=?");$q->execute([json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),$id]);
        $db->commit();return $update;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
