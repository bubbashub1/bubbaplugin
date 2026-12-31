<?php
declare(strict_types=1);
require_once __DIR__.'/listing-directory-write.php';

/** Existing shared relationship only. No schema changes or transfer of venue ownership. */
function bh_venue_assignment_state(PDO $db,int $venueId,bool $lock=false): array {
    $schema=bh_listing_directory_schema($db);
    $vc=bh_listing_schema_columns($schema,'bh_venues');$lc=bh_listing_schema_columns($schema,'bh_activity_venues');
    if(!bh_listing_schema_has($vc,['id'])||!bh_listing_schema_has($lc,['activity_id','venue_id']))throw new DomainException('Shared venue links are not installed or have an unsupported layout.');
    $name=in_array('venue_name',$vc,true)?'venue_name':(in_array('name',$vc,true)?'name':null);
    if(!$name)throw new DomainException('Venue name column is unavailable.');
    $q=$db->prepare('SELECT id,`'.$name.'` AS venue_name,'.(in_array('activity_id',$vc,true)?'activity_id':'NULL AS activity_id').' FROM bh_venues WHERE id=?'.($lock?' FOR UPDATE':''));
    $q->execute([$venueId]);$venue=$q->fetch(PDO::FETCH_ASSOC);if(!$venue)throw new DomainException('Venue not found.');
    $primary=in_array('is_primary',$lc,true);
    $q=$db->prepare('SELECT activity_id,'.($primary?'is_primary':'0 AS is_primary').' FROM bh_activity_venues WHERE venue_id=? ORDER BY activity_id'.($lock?' FOR UPDATE':''));
    $q->execute([$venueId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    $assigned=[];$protected=[];
    foreach($rows as $row){$id=(int)$row['activity_id'];$assigned[]=$id;if((int)$row['is_primary']===1)$protected[$id]='Primary venue link';}
    if((int)$venue['activity_id']>0)$protected[(int)$venue['activity_id']]='Original venue owner';
    // A timetable or booking reference cannot be removed through the assignment dialog.
    $tables=['bh_venues','bh_activities','bh_activity_venues'];
    foreach(['bh_activity_schedules','bh_booking_slots'] as $table){
        $q=$db->prepare('SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$table]);$cols=$q->fetchAll(PDO::FETCH_COLUMN);
        if(!$cols)continue;
        if(!bh_listing_schema_has($cols,['activity_id','venue_id']))throw new DomainException('A related table has an unsupported layout: '.$table);
        $tables[]=$table;
        $q=$db->prepare('SELECT activity_id FROM `'.$table.'` WHERE venue_id=?'.($lock?' FOR UPDATE':''));$q->execute([$venueId]);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id)if((int)$id>0)$protected[(int)$id]='Timetable or booking uses this venue';
    }
    $ids=array_values(array_unique(array_merge($assigned,array_keys($protected))));sort($ids,SORT_NUMERIC);ksort($protected);
    if($lock)bh_listing_require_transactional($db,$tables);
    return ['venue'=>$venue,'assigned_ids'=>$ids,'junction_ids'=>$assigned,'protected'=>$protected,'has_primary'=>$primary,'version'=>hash('sha256',json_encode([$venue,$rows,$protected],JSON_THROW_ON_ERROR))];
}
function bh_venue_assignment_save(PDO $db,int $venueId,array $desired,mixed $version): array {
    if(!array_is_list($desired)||count($desired)>500)throw new InvalidArgumentException('Choose up to 500 listings.');
    $ids=[];foreach($desired as $id){$v=filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if($v===false||isset($ids[$v]))throw new InvalidArgumentException('Invalid or duplicate listing ID.');$ids[$v]=$v;}
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$db->beginTransaction();
    try{
        $state=bh_venue_assignment_state($db,$venueId,true);
        if(!is_string($version)||!hash_equals($state['version'],$version))throw new DomainException('Venue assignments changed. Reopen the dialog and review the current links.');
        if(array_diff(array_keys($state['protected']),$ids))throw new DomainException('Original, primary, scheduled or booked links cannot be removed here.');
        $add=array_diff($ids,$state['assigned_ids']);$remove=array_diff($state['junction_ids'],$ids);
        if($add){$q=$db->prepare('SELECT id,status FROM bh_activities WHERE id IN ('.implode(',',array_fill(0,count($add),'?')).') FOR UPDATE');$q->execute(array_values($add));$rows=$q->fetchAll(PDO::FETCH_ASSOC);if(count($rows)!==count($add))throw new DomainException('A selected listing no longer exists.');
            foreach($rows as $row)if(in_array(strtolower(trim((string)$row['status'])),['archived','closed','trash','deleted'],true))throw new DomainException('Archived listings cannot receive new venue links.');
        }
        $insert=$db->prepare('INSERT INTO bh_activity_venues(activity_id,venue_id'.($state['has_primary']?',is_primary':'').') VALUES (?,?'.($state['has_primary']?',0':'').')');
        foreach($add as $id)$insert->execute([$id,$venueId]);
        $delete=$db->prepare('DELETE FROM bh_activity_venues WHERE activity_id=? AND venue_id=?');
        foreach($remove as $id)$delete->execute([$id,$venueId]);
        $db->commit();return ['added'=>count($add),'removed'=>count($remove),'assigned'=>count($ids)];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/** Older destructive venue operations must not detach shared, modern or booked data. */
function bh_venue_assert_legacy_remap_safe(PDO $db,array $venueIds): void {
    if(!$db->inTransaction()||!$venueIds)throw new LogicException('Venue guard requires locked venue rows.');
    $q=$db->query("SELECT TABLE_NAME,COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('bh_activity_venues','bh_activity_schedules','bh_booking_slots')");
    $columns=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$columns[$row['TABLE_NAME']][]=$row['COLUMN_NAME'];
    foreach($columns as $table=>$fields){
        if(!in_array('venue_id',$fields,true))throw new DomainException('Related venue layout is unsupported; no location removed.');
        bh_listing_require_transactional($db,[$table]);
        $s=$db->prepare('SELECT venue_id FROM `'.$table.'` WHERE venue_id IN ('.implode(',',array_fill(0,count($venueIds),'?')).') FOR UPDATE');$s->execute(array_values($venueIds));
        if($s->fetchColumn()!==false)throw new DomainException('A shared listing, modern timetable or booking uses this venue. Review connected records before removing or merging it.');
    }
}
