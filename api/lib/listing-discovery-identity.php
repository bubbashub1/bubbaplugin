<?php
declare(strict_types=1);
require_once __DIR__.'/discovery.php';
require_once __DIR__.'/listing-directory-schema.php';

/** URL equivalence is intentionally path/query specific, never an entire host. */
function bh_discovery_identity_url(string $url): ?string {
    $url=bh_discovery_canonicalize_url($url);
    if($url===null)return null;
    $parts=parse_url($url);$host=(string)$parts['host'];
    if(str_starts_with($host,'www.'))$host=substr($host,4);
    return $host.(isset($parts['port'])?':'.$parts['port']:'').($parts['path']??'/').(isset($parts['query'])?'?'.$parts['query']:'');
}

function bh_discovery_identity_text(string $value): string {
    $value=html_entity_decode(strip_tags($value),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $value=function_exists('mb_strtolower')?mb_strtolower($value,'UTF-8'):strtolower($value);
    $value=str_replace(['&',"'",'’'],[' and ','',''],$value);
    return trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',$value)??'');
}

function bh_discovery_identity_name(string $value): string {
    $name=bh_discovery_identity_text($value);
    // Match complete activity titles; do not conflate baby and toddler classes
    // because they have the same organiser or generic activity words.
    $generic=['stay','play','parent','parents','tots','kids','music','dance','sensory','swimming','swim','messy','craft','crafts','sing','singing','weekly','morning','afternoon','free','session','sessions','support','drop','dropin','local','fun','together','new','online','time'];
    $distinct=array_diff(bh_discovery_text_name_tokens($name),$generic);
    return count($distinct)>=2?$name:'';
}

/** UK full postcodes only; a broad county or search scope is not a location identity. */
function bh_discovery_identity_postcodes(array $values): array {
    $result=[];
    foreach($values as $value){
        if(!is_string($value))continue;
        preg_match_all('/\b(?:GIR\s*0AA|[A-Z]{1,2}[0-9][A-Z0-9]?\s*[0-9][A-Z]{2})\b/i',$value,$matches);
        foreach($matches[0]??[] as $match)$result[strtoupper(preg_replace('/\s+/','',$match)??'')]=true;
    }
    return array_keys($result);
}

/** Each identity pairs one activity title with its own specific location. */
function bh_discovery_identity_keys(array $candidate): array {
    $keys=[];$names=[];
    $add=static function($title,array $postcodes,$town='',$venue='')use(&$keys,&$names):void{
        if(!is_string($title)||($name=bh_discovery_identity_name($title))==='')return;
        $names[$name]=true;
        if(count($postcodes)===1)$keys['postcode|'.$name.'|'.$postcodes[0]]=true;
        $town=is_string($town)?bh_discovery_identity_text($town):'';
        $venue=is_string($venue)?bh_discovery_identity_text($venue):'';
        if($town!==''&&$venue!==''&&strlen($venue)>4)$keys['venue|'.$name.'|'.$town.'|'.$venue]=true;
    };
    // The administrator's saved/reviewed details are an independent alias.
    foreach(['archive_identity','draft'] as $field){
        $d=$candidate[$field]??null;
        if(is_array($d))$add($d['title']??'',bh_discovery_identity_postcodes([$d['venue_postcode']??'']),$d['venue_town']??'',$d['venue_name']??'');
    }
    $v=is_array($candidate['verification']??null)?$candidate['verification']:[];
    $title=is_string($candidate['title']??null)?$candidate['title']:'';
    $locations=is_array($v['schema_locations']??null)?$v['schema_locations']:[];
    // The result must itself supply a full postcode; generic organisation
    // JSON-LD addresses are only a conflict check, never activity proof.
    $explicit=bh_discovery_identity_postcodes([$candidate['postcode']??'', $title,$candidate['snippet']??'']);
    $all=bh_discovery_identity_postcodes(array_merge($explicit,$locations));
    $add($title,count($all)===1?$explicit:[],$candidate['town']??'',$candidate['venue_name']??'');
    $events=is_array($v['schema_activities']??null)?$v['schema_activities']:[];
    // An unrelated organisation or venue name, or a page listing multiple
    // events, is never treated as the candidate's activity identity.
    if(count($events)===1&&is_array($events[0])){
        $e=$events[0];$eventName=is_string($e['name']??null)?bh_discovery_identity_text($e['name']):'';
        $resultName=bh_discovery_identity_text($title);
        if($eventName!==''&&str_contains(' '.$resultName.' ',' '.$eventName.' ')){
            $add($e['name'],bh_discovery_identity_postcodes([$e['postcode']??'']),$e['town']??'',$e['venue_name']??'');
        }
    }
    return ['keys'=>array_keys($keys),'names'=>array_keys($names)];
}

function bh_discovery_identity_urls(array $candidate,?string $source=null): array {
    $urls=[$source,$candidate['website']??null,$candidate['canonical_website']??null,$candidate['draft']['website']??null];
    $keys=[];
    foreach($urls as $url)if(is_string($url)&&($key=bh_discovery_identity_url($url))!==null)$keys[$key]=true;
    return array_keys($keys);
}

function bh_discovery_identity_index(): array {return ['keys'=>[],'urls'=>[],'names'=>[]];}

/** Store compact summaries in indexes rather than retaining every candidate JSON. */
function bh_discovery_identity_add(array &$index,array $candidate,array $record): void {
    $identity=bh_discovery_identity_keys($candidate);
    $record['names']=$identity['names'];$record['keys']=$identity['keys'];
    foreach($identity['keys'] as $key)$index['keys'][$key]??=$record;
    foreach(bh_discovery_identity_urls($candidate,$record['source_url']??null) as $key){
        // More than one group may share a URL. Keep independent names for
        // existing-directory comparisons; archive finding URLs remain exact.
        $byName=implode('|',$identity['names']);
        $index['urls'][$key][$byName]??=$record;
    }
    foreach($identity['names'] as $name){
        $id=($record['kind']??'finding').':'.($record['id']??0);
        if(count($index['names'][$name]??[])<5)$index['names'][$name][$id]??=$record;
    }
}

/** Strong duplicate = exact specific activity+location, or the same saved
 * finding URL. A directory URL alone is weaker: organisers may share it.
 */
function bh_discovery_identity_match(array $index,array $candidate,?string $source=null,bool $directory=false): ?array {
    $identity=bh_discovery_identity_keys($candidate);
    foreach($identity['keys'] as $key){
        if(!isset($index['keys'][$key]))continue;
        $record=$index['keys'][$key];
        if(str_starts_with($key,'venue|')){
            $name=explode('|',$key)[1];$prefix='postcode|'.$name.'|';
            $new=array_values(array_filter($identity['keys'],static fn($k)=>str_starts_with($k,$prefix)));
            $old=array_values(array_filter($record['keys'],static fn($k)=>str_starts_with($k,$prefix)));
            if($new&&$old&&!array_intersect($new,$old))continue;
        }
        return $record+['reason'=>'Same specific activity name and postcode or venue/town.'];
    }
    foreach(bh_discovery_identity_urls($candidate,$source) as $url){
        foreach($index['urls'][$url]??[] as $record){
            if($directory){
                if(!array_intersect($identity['names'],$record['names']))continue;
                // A different explicit location may be another branch at
                // the same website; only warn, do not suppress it.
                if($identity['keys']&&$record['keys']&&!array_intersect($identity['keys'],$record['keys']))continue;
            }
            return $record+['reason'=>'Same normalised activity source URL'.($directory?' and activity name.':'.')];
        }
    }
    return null;
}

function bh_discovery_identity_warnings(array $index,array $candidate,?string $source=null): array {
    $identity=bh_discovery_identity_keys($candidate);$matches=[];
    $add=static function(array $record,string $reason)use(&$matches):void{
        $key=($record['kind']??'finding').':'.($record['id']??0);
        $matches[$key]=$record+['reason'=>$reason];
    };
    foreach($identity['names'] as $name)foreach($index['names'][$name]??[] as $record)$add($record,'Matching activity name; specific location is unconfirmed or different.');
    foreach(bh_discovery_identity_urls($candidate,$source) as $url)foreach($index['urls'][$url]??[] as $record)$add($record,'Same website URL; confirm whether this is a distinct activity.');
    return array_slice(array_values($matches),0,3);
}

/** Read existing rows on the same directory connection, including private
 * drafts. One activity can have several venues; do not merge their addresses.
 */
function bh_discovery_directory_index(PDO $db,array $schema): array {
    $index=bh_discovery_identity_index();
    $ac=bh_listing_schema_columns($schema,'bh_activities');
    $vc=bh_listing_schema_columns($schema,'bh_venues');
    $lc=bh_listing_schema_columns($schema,'bh_activity_venues');
    if(!bh_listing_schema_has($ac,['id','title']))throw new RuntimeException('Cannot identify listings in the current directory.');
    $fields=['a.id','a.title'];$join='';
    foreach(['website','town','postcode'] as $field)$fields[]=in_array($field,$ac,true)?'a.`'.$field.'` AS activity_'.$field:'NULL AS activity_'.$field;
    if(bh_listing_schema_has($vc,['id','activity_id']))$join=' LEFT JOIN bh_venues v ON v.activity_id=a.id';
    elseif(in_array('id',$vc,true)&&bh_listing_schema_has($lc,['activity_id','venue_id']))$join=' LEFT JOIN bh_activity_venues av ON av.activity_id=a.id LEFT JOIN bh_venues v ON v.id=av.venue_id';
    foreach(['venue_name','town','postcode'] as $field)$fields[]=$join&&in_array($field,$vc,true)?'v.`'.$field.'` AS venue_'.$field:'NULL AS venue_'.$field;
    $q=$db->query('SELECT '.implode(',',$fields).' FROM bh_activities a'.$join);
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $candidate=['title'=>$r['title'],'website'=>$r['activity_website'],'town'=>$r['venue_town']?:$r['activity_town'],'postcode'=>$r['venue_postcode']?:$r['activity_postcode'],'venue_name'=>$r['venue_venue_name']];
        bh_discovery_identity_add($index,$candidate,['kind'=>'directory','id'=>(int)$r['id'],'title'=>$r['title'],'source_url'=>$r['activity_website']]);
    }
    return $index;
}

/** Persist only explicitly reviewed archive identity fields in the existing
 * candidate JSON; the archive is the existing rejected finding state.
 */
function bh_discovery_archive_identity_input(array $input): array {
    $out=[];
    foreach(['title'=>190,'venue_name'=>190,'venue_town'=>120,'venue_postcode'=>20] as $field=>$max){
        $value=$input[$field]??'';
        if(!is_string($value)||strlen($value)>$max||preg_match('/[\x00-\x1F\x7F]/',$value))throw new InvalidArgumentException('Invalid archive '.$field.'.');
        $out[$field]=trim($value);
    }
    if($out['venue_postcode']!==''&&!preg_match('/^(?:GIR 0AA|[A-Z]{1,2}[0-9][A-Z0-9]?\s*[0-9][A-Z]{2})$/iD',$out['venue_postcode']))throw new InvalidArgumentException('Enter a full UK postcode or leave it blank.');
    return $out;
}

function bh_discovery_identity_lock(PDO $db): bool {
    return (int)$db->query("SELECT GET_LOCK('bh_listing_discovery_identity_write',3)")->fetchColumn()===1;
}
function bh_discovery_identity_unlock(PDO $db): void {
    $db->query("SELECT RELEASE_LOCK('bh_listing_discovery_identity_write')");
}

/** The worker indexes all historic findings, then refreshes any human
 * decisions made during its run immediately before inserting a candidate.
 */
function bh_discovery_finding_indexes(PDO $db,?string $since,array &$archive,array &$known): void {
    $sql="SELECT id,source_url,candidate_json,review_status FROM bh_listing_check_findings WHERE check_type='discovery' AND finding_type='discovery_candidate'";
    if($since!==null)$sql.=' AND reviewed_at>=?';
    $q=$db->prepare($sql);$q->execute($since===null?[]:[$since]);
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $c=json_decode((string)$r['candidate_json'],true);if(!is_array($c))$c=[];
        $record=['kind'=>$r['review_status']==='rejected'?'archive':'finding','id'=>(int)$r['id'],'title'=>$c['archive_identity']['title']??$c['draft']['title']??$c['title']??'Discovery candidate','source_url'=>(string)$r['source_url']];
        // Every existing finding remains de-duplicated, irrespective of its
        // current decision. A restored record is already in the review queue.
        bh_discovery_identity_add($known,$c,$record);
        if($r['review_status']==='rejected')bh_discovery_identity_add($archive,$c,$record);
    }
}


/** Called under the short discovery identity lock and inside a transaction. */
function bh_discovery_review_archive(PDO $db,int $id,bool $restore,?array $identity=null): void {
    if(!$db->inTransaction())throw new LogicException('Archive decisions require a transaction.');
    $q=$db->prepare("SELECT candidate_json,review_status,activity_id FROM bh_listing_check_findings WHERE id=? AND check_type='discovery' AND finding_type='discovery_candidate' FOR UPDATE");
    $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row||$row['activity_id'])throw new DomainException('This finding cannot be archived or restored.');
    if($restore?!in_array($row['review_status'],['rejected','correct','incorrect','resolved','approved'],true):!in_array($row['review_status'],['new','follow_up'],true))throw new DomainException('This discovery decision has changed. Refresh before continuing.');
    $candidate=json_decode((string)$row['candidate_json'],true,512,JSON_THROW_ON_ERROR);
    if(!is_array($candidate))throw new DomainException('The stored candidate cannot be reviewed.');
    if(!$restore&&$identity!==null)$candidate['archive_identity']=bh_discovery_archive_identity_input($identity);
    $candidate[$restore?'restored_at':'archived_at']=gmdate('c');
    $q=$db->prepare("UPDATE bh_listing_check_findings SET candidate_json=?,review_status=?,reviewed_at=NOW() WHERE id=?");
    $q->execute([json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),$restore?'new':'rejected',$id]);
}
