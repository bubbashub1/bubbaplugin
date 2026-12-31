<?php
declare(strict_types=1);

/** Inspect the installed public-directory relationship layout without migrating it. */
function bh_public_activity_layout(PDO $db): array {
    $rows=$db->query("SELECT TABLE_NAME,COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN('bh_venues','bh_activity_venues','bh_activity_schedules','bh_sessions')")->fetchAll(PDO::FETCH_ASSOC);
    $columns=[];foreach($rows as $row)$columns[$row['TABLE_NAME']][]=$row['COLUMN_NAME'];
    $venues=$columns['bh_venues']??[];$links=$columns['bh_activity_venues']??[];$modernCols=$columns['bh_activity_schedules']??[];$legacyCols=$columns['bh_sessions']??[];
    $has=static fn(array $cols,array $required): bool=>!array_diff($required,$cols);
    $hasVenues=$has($venues,['id']);$direct=$has($venues,['id','activity_id']);
    $linked=$hasVenues&&$has($links,['activity_id','venue_id']);
    $scheduleLink=$hasVenues&&$has($modernCols,['activity_id','venue_id']);
    $modern=$scheduleLink&&$has($modernCols,['id','day_of_week','start_time']);
    $legacy=$direct&&$has($legacyCols,['id','venue_id','day_of_week','start_time']);
    // Normalize optional venue column names. Even an absent relationship returns empty venues rather than a failing join.
    $vSelect=[];foreach(['id','town','region','postcode','latitude','longitude','notes'] as $field)$vSelect[]=($hasVenues&&in_array($field,$venues,true)?'`'.$field.'`':'NULL').' AS `'.$field.'`';
    foreach(['venue_name'=>['venue_name','name'],'address'=>['address','address_line_1']] as $alias=>$alternatives){
        $parts=[];foreach($alternatives as $field)if($hasVenues&&in_array($field,$venues,true))$parts[]="NULLIF(`".$field."`,'')";
        $vSelect[]=($parts?'COALESCE('.implode(',',$parts).',NULL)':'NULL').' AS `'.$alias.'`';
    }
    $normalized='(SELECT '.implode(',',$vSelect).($hasVenues?' FROM bh_venues':'').')';
    $refs=[];
    if($direct)$refs[]='SELECT activity_id,id AS venue_id FROM bh_venues WHERE activity_id IS NOT NULL';
    if($linked)$refs[]='SELECT activity_id,venue_id FROM bh_activity_venues';
    if($scheduleLink)$refs[]='SELECT activity_id,venue_id FROM bh_activity_schedules';
    // Union distinct preserves all proven direct, linked and activity-owned scheduled venues without duplicate cards.
    $venueJoin=$refs?'LEFT JOIN ('.implode(' UNION ',$refs).') vr ON vr.activity_id=a.id LEFT JOIN '.$normalized.' v ON v.id=vr.venue_id':'LEFT JOIN '.$normalized.' v ON 1=0';
    $dayParts=[];$dayParams=[];
    if($modern){$dayParts[]='EXISTS (SELECT 1 FROM bh_activity_schedules sm WHERE sm.activity_id=a.id AND (sm.venue_id IS NULL OR EXISTS (SELECT 1 FROM bh_venues vm WHERE vm.id=sm.venue_id)) AND sm.day_of_week=:day_modern)';$dayParams[]=':day_modern';}
    $legacyGuard=$modern?' AND NOT EXISTS (SELECT 1 FROM bh_activity_schedules sm WHERE sm.activity_id=vl.activity_id AND sm.venue_id=sl.venue_id)':'';
    if($legacy){$dayParts[]='EXISTS (SELECT 1 FROM bh_sessions sl INNER JOIN bh_venues vl ON vl.id=sl.venue_id WHERE vl.activity_id=a.id AND sl.day_of_week=:day_legacy'.$legacyGuard.')';$dayParams[]=':day_legacy';}
    return ['venue_join'=>$venueJoin,'modern'=>$modern,'legacy'=>$legacy,'modern_columns'=>$modernCols,'legacy_columns'=>$legacyCols,'legacy_guard'=>$legacyGuard,'day_where'=>$dayParts?'('.implode(' OR ',$dayParts).')':'1=0','day_params'=>$dayParams];
}

/** Only known optional columns are selected; legacy sessions without class_name still load. */
function bh_public_activity_session_sql(array $layout,bool $modern,string $placeholders): string {
    if(!preg_match('/^\?(?:,\?)*$/D',$placeholders)||!$layout[$modern?'modern':'legacy'])throw new LogicException('Unsupported session layout');
    $columns=$layout[$modern?'modern_columns':'legacy_columns'];$alias=$modern?'s':'sl';
    $pick=static fn(string $field,string $fallback='NULL'): string=>in_array($field,$columns,true)?$alias.'.`'.$field.'` AS `'.$field.'`':$fallback.' AS `'.$field.'`';
    $select=[$alias.'.id',$modern?'s.activity_id':'vl.activity_id',$alias.'.venue_id',$alias.'.day_of_week',$alias.'.start_time'];
    foreach(['end_time','class_name','price','term_time_only','frequency','start_date','end_date'] as $field)$select[]=$pick($field,$field==='term_time_only'?'0':'NULL');
    $duration=in_array('end_time',$columns,true)?'TIMESTAMPDIFF(MINUTE,'.$alias.'.start_time,'.$alias.'.end_time)':'NULL';$select[]=$pick('duration_minutes',$duration);
    if($modern)return 'SELECT '.implode(',',$select).' FROM bh_activity_schedules s WHERE (s.venue_id IS NULL OR EXISTS (SELECT 1 FROM bh_venues v WHERE v.id=s.venue_id)) AND s.activity_id IN ('.$placeholders.') ORDER BY s.day_of_week,s.start_time,s.id';
    return 'SELECT '.implode(',',$select).' FROM bh_sessions sl INNER JOIN bh_venues vl ON vl.id=sl.venue_id WHERE vl.activity_id IN ('.$placeholders.')'.$layout['legacy_guard'].' ORDER BY sl.id';
}
