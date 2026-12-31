<?php
declare(strict_types=1);

/** Compare display text conservatively; never infer that different words mean the same thing. */
function bh_quality_key($value): string {
    $text=html_entity_decode(strip_tags(trim((string)$value)), ENT_QUOTES|ENT_HTML5, 'UTF-8');
    $text=function_exists('mb_strtolower')?mb_strtolower($text,'UTF-8'):strtolower($text);
    $text=str_replace('&',' and ',$text);
    return trim(preg_replace('/[^\pL\pN]+/u',' ',$text)??'');
}

function bh_quality_postcode($value): string {
    $text=strtoupper(preg_replace('/\s+/','',trim((string)$value))??'');
    return preg_match('/^(?:GIR0AA|[A-Z]{1,2}[0-9][A-Z0-9]?[0-9][A-Z]{2})$/D',$text)?$text:'';
}

/**
 * Review evidence only, within the supplied scan. A shared location is not evidence
 * that separate sessions are the same event. Never creates, deletes or combines rows.
 */
function bh_quality_review(array $rows): array {
    $strong=[]; $weakVenue=[]; $weakOrganiser=[]; $category=[]; $postcodes=[]; $matches=[]; $variants=[];
    foreach($rows as $i=>$row){
        $title=bh_quality_key($row['title']??'');
        $raw=trim((string)($row['category']??''));
        $categoryKey=bh_quality_key($raw);
        if($categoryKey!=='')$category[$categoryKey][$raw][]=$i;
        if($title===''||in_array($title,['untitled','untitled listing','new listing','tbc','tbd','unknown','test'],true))continue;
        $activity=bh_quality_postcode($row['postcode']??'');
        $venue=bh_quality_postcode($row['venue_postcode']??'');
        // Conflicting location evidence must be resolved before suggesting a match.
        if($activity!==''&&$venue!==''&&$activity!==$venue)continue;
        $postcode=$venue!==''?$venue:$activity;
        $postcodes[$i]=$postcode;
        if($postcode!=='')$strong[$title.'|'.$postcode][]=$i;
        $town=bh_quality_key($row['venue_town']??'');
        if($town==='')$town=bh_quality_key($row['town']??'');
        $venueName=bh_quality_key($row['venue_venue_name']??'');
        $organiser=(int)($row['organiser_id']??0);
        if($town!==''){
            if($venueName!=='')$weakVenue[$title.'|'.$town.'|'.$venueName][]=$i;
            if($organiser>0)$weakOrganiser[$title.'|'.$town.'|'.$organiser][]=$i;
        }
    }
    $assign=static function(array $indices,string $evidence,string $level) use (&$matches,$rows): void {
        if(count($indices)<2)return;
        // A bounded sample is enough to find other records without making large groups quadratic.
        $sample=array_slice($indices,0,11);
        foreach($indices as $i){
            if(isset($matches[$i]))continue;
            $other=[];
            foreach($sample as $j){
                if($i===$j)continue;
                $other[]=(int)$rows[$j]['id'];
                if(count($other)===10)break;
            }
            $matches[$i]=['level'=>$level,'evidence'=>$evidence,'other_ids'=>$other,'other_count'=>count($indices)-1];
        }
    };
    foreach($strong as $indices)$assign($indices,'Same normalised title and full postcode','stronger');
    // Prefer venue evidence to organiser evidence and suppress a weak group with conflicting postcodes.
    foreach(['Same title, town and venue name'=>$weakVenue,'Same title, town and organiser'=>$weakOrganiser] as $evidence=>$groups){
        foreach($groups as $indices){
            $known=[];
            foreach($indices as $i)if(($postcodes[$i]??'')!=='')$known[$postcodes[$i]]=true;
            if(count($known)>1)continue;
            $assign($indices,$evidence,'weaker');
        }
    }
    $groups=[];
    foreach($category as $labels){
        if(count($labels)<2)continue;
        $examples=[];$count=0;
        foreach($labels as $label=>$indices){
            foreach($indices as $i)$variants[$i]=true;
            $count+=count($indices);
            $examples[]=['label'=>(string)$label,'count'=>count($indices)];
        }
        usort($examples,static fn($a,$b)=>$b['count']<=>$a['count']?:strcmp($a['label'],$b['label']));
        $groups[]=['labels'=>array_slice($examples,0,20),'label_count'=>count($examples),'listing_count'=>$count];
    }
    usort($groups,static fn($a,$b)=>$b['listing_count']<=>$a['listing_count']);
    return ['matches'=>$matches,'category_variants'=>$variants,'category_groups'=>array_slice($groups,0,50),'category_group_count'=>count($groups)];
}
