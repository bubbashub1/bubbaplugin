<?php
declare(strict_types=1);
require_once __DIR__.'/listing-directory-write.php';

/** Only known directory relationships can be used as write destinations. */
function bh_listing_research_reference(PDO $db,string $table,string $key,int $id,bool $lock): array {
    $allowed=['bh_activities'=>['organiser_id'],'bh_venues'=>['activity_id'],'bh_activity_venues'=>['activity_id','venue_id'],'bh_activity_schedules'=>['activity_id','venue_id']];
    if(!in_array($key,$allowed[$table]??[],true))throw new LogicException('Unsupported directory relationship.');
    $column=$table==='bh_activities'||$table==='bh_venues'?'id':($key==='activity_id'?'venue_id':'activity_id');
    $q=$db->prepare('SELECT `'.$column.'` FROM `'.$table.'` WHERE `'.$key.'`=?'.($lock?' FOR UPDATE':''));
    $q->execute([$id]);return $q->fetchAll(PDO::FETCH_COLUMN);
}

function bh_listing_research_row(PDO $db,string $table,int $id,bool $lock=false): ?array {
    if(!in_array($table,['bh_activities','bh_organisers','bh_venues'],true))throw new LogicException('Unsupported directory record.');
    $q=$db->prepare('SELECT * FROM `'.$table.'` WHERE id=?'.($lock?' FOR UPDATE':''));
    $q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** Read one proven venue, preferring primary junction links, then direct and scheduled venues.
 * The same selected venue supplies every field; nullable direct ownership is not an excuse to ignore junction links. */
function bh_listing_research_venue_projection(array $schema): array {
    $vc=bh_listing_schema_columns($schema,'bh_venues');$lc=bh_listing_schema_columns($schema,'bh_activity_venues');$sc=bh_listing_schema_columns($schema,'bh_activity_schedules');
    if(!in_array('id',$vc,true))return [];
    $ids=[];
    if(bh_listing_schema_has($lc,['activity_id','venue_id'])){
        $order=in_array('is_primary',$lc,true)?'av.is_primary DESC,av.venue_id':'av.venue_id';
        $ids[]='(SELECT av.venue_id FROM bh_activity_venues av INNER JOIN bh_venues v ON v.id=av.venue_id WHERE av.activity_id=a.id ORDER BY '.$order.' LIMIT 1)';
    }
    if(in_array('activity_id',$vc,true))$ids[]='(SELECT v.id FROM bh_venues v WHERE v.activity_id=a.id ORDER BY v.id LIMIT 1)';
    if(bh_listing_schema_has($sc,['activity_id','venue_id']))$ids[]='(SELECT v.id FROM bh_activity_schedules s INNER JOIN bh_venues v ON v.id=s.venue_id WHERE s.activity_id=a.id ORDER BY v.id LIMIT 1)';
    if(!$ids)return [];
    $id='COALESCE('.implode(',',$ids).',NULL)';
    $select=[];
    foreach(['town','region','postcode'] as $field)if(in_array($field,$vc,true))$select[]='(SELECT v.`'.$field.'` FROM bh_venues v WHERE v.id='.$id.' LIMIT 1) AS venue_'.$field;
    return $select;
}

/** Preview destinations using actual rows, not a guessed schema or client-provided identifiers.
 * For a related row, every known ownership path must be exclusive to this activity.
 */
function bh_listing_research_targets(PDO $db,array $schema,array $activity,array $suggestions,bool $lock=false): array {
    $aid=(int)$activity['id'];$targets=[];$blocked=[];$org=null;$orgExclusive=false;$venue=null;$venueExclusive=false;$venueAmbiguous=false;
    $blank=static fn($v):bool=>trim((string)($v??''))==='';
    $contacts=['website'=>'website','contact_email'=>'email','contact_phone'=>'phone'];
    $orgCols=bh_listing_schema_columns($schema,'bh_organisers');
    $vc=bh_listing_schema_columns($schema,'bh_venues');
    $lc=bh_listing_schema_columns($schema,'bh_activity_venues');
    $sc=bh_listing_schema_columns($schema,'bh_activity_schedules');
    $orgTables=['bh_activities','bh_organisers'];$venueTables=['bh_activities','bh_venues'];
    if(isset($suggestions['price_from'])&&bh_listing_price_missing($activity)!==false){
        $projection=bh_listing_schedule_projection($sc,bh_listing_schema_columns($schema,'bh_sessions'),$vc);
        if($projection){$q=$db->prepare('SELECT '.implode(',',$projection).' FROM bh_activities a WHERE a.id=?');$q->execute([$aid]);$current=$q->fetch(PDO::FETCH_ASSOC);if($current)$activity=array_merge($activity,$current);}
    }
    if(array_intersect(array_keys($suggestions),array_keys($contacts))&&(int)($activity['organiser_id']??0)>0&&in_array('id',$orgCols,true)){
        $org=bh_listing_research_row($db,'bh_organisers',(int)$activity['organiser_id'],$lock);
        if($org){
            $refs=bh_listing_research_reference($db,'bh_activities','organiser_id',(int)$org['id'],$lock);
            $orgExclusive=count($refs)===1&&(int)$refs[0]===$aid;
        }
    }
    if(array_intersect(array_keys($suggestions),['town','postcode'])&&in_array('id',$vc,true)){
        $direct=in_array('activity_id',$vc,true);$linked=bh_listing_schema_has($lc,['activity_id','venue_id']);
        $scheduled=bh_listing_schema_has($sc,['activity_id','venue_id']);
        // Union all proven references, ignoring NULL schedule venues. Multiple real venues remain manual.
        $ids=[];
        if($direct)$ids=array_merge($ids,bh_listing_research_reference($db,'bh_venues','activity_id',$aid,$lock));
        if($linked)$ids=array_merge($ids,bh_listing_research_reference($db,'bh_activity_venues','activity_id',$aid,$lock));
        if($scheduled)$ids=array_merge($ids,bh_listing_research_reference($db,'bh_activity_schedules','activity_id',$aid,$lock));
        $ids=array_values(array_unique(array_filter(array_map('intval',$ids),static fn($id)=>$id>0)));
        $venueAmbiguous=$venueAmbiguous||count($ids)>1;
        if(count($ids)===1&&$ids[0]>0){
            $venue=bh_listing_research_row($db,'bh_venues',$ids[0],$lock);
            if(!$venue)$venueAmbiguous=true;
            else{
                $venueExclusive=!$direct||$venue['activity_id']===null||(int)$venue['activity_id']===$aid;
                if($linked){$venueTables[]='bh_activity_venues';foreach(bh_listing_research_reference($db,'bh_activity_venues','venue_id',$ids[0],$lock) as $ref)if((int)$ref!==$aid)$venueExclusive=false;}
                if($scheduled){$venueTables[]='bh_activity_schedules';foreach(bh_listing_research_reference($db,'bh_activity_schedules','venue_id',$ids[0],$lock) as $ref)if((int)$ref!==$aid)$venueExclusive=false;}
            }
        }elseif($ids)$venueAmbiguous=true;
        // An unrecognised relationship cannot establish exclusive ownership.
        if(($lc&&!$linked)||($sc&&!$scheduled))$venueExclusive=false;
    }
    foreach($suggestions as $field=>$suggestion){
        $reason='This field is not supported for automatic application.';
        if(!is_string($field)||!isset(bh_listing_approval_fields()[$field])||!is_array($suggestion)){$blocked[$field]=$reason;continue;}
        $table='bh_activities';$column=$field;$record=$activity;$tables=['bh_activities'];$label='Activity #'.$aid;
        if(!$blank($activity[$field]??null)||($field==='description'&&!$blank($activity['short_description']??null)))$reason='A current value already exists.';
        elseif($field==='price_from'&&bh_listing_price_missing($activity)===false)$reason='A current price or explicit free status already exists.';
        elseif(isset($contacts[$field])){
            $relatedColumn=$contacts[$field];
            if($org&&!$blank($org[$relatedColumn]??null))$reason='The linked organiser already has a value.';
            elseif(array_key_exists($field,$activity))$reason='';
            elseif($org&&array_key_exists($relatedColumn,$org)&&$orgExclusive){$table='bh_organisers';$column=$relatedColumn;$record=$org;$tables=$orgTables;$label='Organiser #'.$org['id'].' (exclusive to this listing)';$reason='';}
            else $reason='No activity-level field or exclusively linked organiser field is available.';
        }elseif(in_array($field,['town','postcode'],true)){
            if($venueAmbiguous)$reason='Multiple or conflicting venues; choose the venue manually.';
            elseif($venue&&!$blank($venue[$field]??null))$reason='The linked venue already has a value.';
            elseif($venue&&!$venueExclusive)$reason='This venue is shared or its exclusive ownership cannot be verified.';
            elseif($venue&&array_key_exists($field,$venue)){$table='bh_venues';$record=$venue;$tables=$venueTables;$label='Venue #'.$venue['id'].' (exclusive to this listing)';$reason='';}
            elseif(array_key_exists($field,$activity))$reason='';
            else $reason='No existing location field is available.';
        }elseif(array_key_exists($field,$activity))$reason='';
        if($reason!==''){$blocked[$field]=$reason;continue;}
        $targets[$field]=['table'=>$table,'column'=>$column,'record_id'=>(int)$record['id'],'label'=>$label,'old_value'=>$record[$column]??null,'tables'=>$tables];
    }
    return ['targets'=>$targets,'blocked'=>$blocked];
}

/** Consent must match the record shown to the reviewer. Never use posted identifiers in SQL. */
function bh_listing_research_target_plan(PDO $db,array $schema,array $activity,array $suggestions,array $selected,array $expected): array {
    if(!$selected||count($selected)>count(bh_listing_approval_fields()))throw new InvalidArgumentException('Select one or more supported suggestions.');
    $chosen=[];foreach($selected as $field){
        if(!is_string($field)||isset($chosen[$field])||!isset($suggestions[$field])||!is_array($suggestions[$field]))throw new InvalidArgumentException('Selected suggestion is not available.');
        $chosen[$field]=$suggestions[$field];
    }
    $preview=bh_listing_research_targets($db,$schema,$activity,$chosen,true);
    $plan=[];$tables=['bh_listing_check_findings','bh_activities'];
    foreach($selected as $field){
        if(!is_string($field)||isset($plan[$field])||!isset($suggestions[$field]))throw new InvalidArgumentException('Selected suggestion is not available.');
        $target=$preview['targets'][$field]??null;
        if(!$target)throw new DomainException(($preview['blocked'][$field]??'Destination unavailable.').' Refresh and review the listing.');
        $shown=$expected[$field]??null;
        if(!is_array($shown)||($shown['table']??null)!==$target['table']||($shown['column']??null)!==$target['column']||($shown['record_id']??null)!==$target['record_id'])throw new DomainException('The displayed destination has changed. Refresh and select the field again.');
        $target['value']=bh_listing_approval_value($field,$suggestions[$field]['value']??null);
        $tables=array_merge($tables,$target['tables']);$plan[$field]=$target;
    }
    bh_listing_require_transactional($db,array_values(array_unique($tables)));
    return $plan;
}

function bh_listing_apply_research_targets(PDO $db,array $plan): void {
    if(!$db->inTransaction())throw new LogicException('Research writes require an active transaction.');
    $allowed=['bh_activities'=>array_keys(bh_listing_approval_fields()),'bh_organisers'=>['website','email','phone'],'bh_venues'=>['town','postcode']];
    foreach($plan as $field=>$target){
        $table=$target['table'];$column=$target['column'];$id=$target['record_id'];
        if(!in_array($column,$allowed[$table]??[],true))throw new LogicException('Unsafe directory destination.');
        $q=$db->prepare('UPDATE `'.$table.'` SET `'.$column.'`=? WHERE id=? AND (`'.$column.'` IS NULL OR TRIM(CAST(`'.$column.'` AS CHAR))=\'\')');
        $q->execute([$target['value'],$id]);
        if($q->rowCount()!==1)throw new DomainException('A selected destination is no longer empty. No changes were applied.');
        $row=bh_listing_research_row($db,$table,$id,true);$actual=$row[$column]??null;
        $matches=$field==='price_from'?is_numeric($actual)&&(float)$actual===(float)$target['value']:(string)$actual===$target['value'];
        if(!$matches)throw new DomainException('The existing column could not store the complete approved value. No changes were applied.');
    }
}
