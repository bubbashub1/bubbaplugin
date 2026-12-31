<?php
declare(strict_types=1);
require_once __DIR__.'/research-evidence.php';

/** A date alone (copyright, article update etc.) is not an activity signal. */
function bh_listing_activity_evidence(string $html, array $row, DateTimeImmutable $today): array {
    $unknown=['assessment'=>'unverified','evidence_quote'=>'','event_date'=>null];
    if ($html==='' || !class_exists('DOMDocument')) return $unknown;
    $page=bh_research_extract_page_evidence($html);
    $identity=bh_research_identity_tokens($row);
    if (!bh_research_page_matches_identity($page['title'],$page['description'],$identity)) return $unknown;
    // Closure language is a lead for human review, not a status change.
    if (preg_match('/\b(?:no longer running|permanently closed|ceased operating|will not be returning)\b/i',$page['text'],$m)){
        return ['assessment'=>'possible_closure','evidence_quote'=>$m[0],'event_date'=>null];
    }
    $dom=new DOMDocument();@$dom->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
    $xp=new DOMXPath($dom);
    $nodes=[];
    foreach($xp->query('//script[@type="application/ld+json"]') as $script){
        $data=json_decode((string)$script->textContent,true);
        if(is_array($data))$nodes[]=$data;
    }
    // Inspect the bounded fetched document only; no remote JSON-LD context fetching.
    $examined=0;
    while($nodes && $examined++<300){
        $node=array_pop($nodes);if(!is_array($node))continue;
        $types=(array)($node['@type']??[]);
        $event=false;foreach($types as $type)if(is_string($type)&&preg_match('~(?:^|/)[A-Za-z]*Event$~',$type))$event=true;
        $name=is_string($node['name']??null)?$node['name']:'';
        $date=$node['startDate']??null;
        $status=is_string($node['eventStatus']??null)?$node['eventStatus']:'';
        if($event&&$name!==''&&is_string($date)&&preg_match('/^\d{4}-\d{2}-\d{2}(?:T.*)?$/D',$date)&&bh_research_page_matches_identity($name,'',$identity)&&!preg_match('/Cancelled|Postponed|Rescheduled/i',$status)){
            $day=substr($date,0,10);$when=DateTimeImmutable::createFromFormat('!Y-m-d',$day,$today->getTimezone());
            if($when&&$when->format('Y-m-d')===$day&&$when>=$today->modify('-90 days')->setTime(0,0)&&$when<=$today->modify('+365 days')->setTime(23,59)){
                return ['assessment'=>'recent_or_future_event','evidence_quote'=>substr($name.' — '.$day,0,500),'event_date'=>$day];
            }
        }
        foreach($node as $child)if(is_array($child))$nodes[]=$child;
    }
    return $unknown;
}
