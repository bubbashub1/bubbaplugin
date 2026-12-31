<?php
declare(strict_types=1);

/**
 * Read-only staging identity assessment. Proposed statements are text only.
 * Never execute any statement returned by this planner on hosting.
 */
function bh_identity_repair_targets(): array {
    return [
        'bh_activities'=>['id'], 'bh_venues'=>['id'], 'bh_activity_schedules'=>['id'],
        'bh_activity_venues'=>['activity_id','venue_id'],
        'bh_organisers'=>['id'], 'bh_sessions'=>['id'], 'bh_users'=>['id']
    ];
}

/** Keep the signedness and size of observed identifiers; refuse unfamiliar types. */
function bh_identity_repair_unsigned_bigint(array $column): bool {
    return preg_match('/^bigint(?:\([0-9]+\))? unsigned$/iD',(string)($column['COLUMN_TYPE']??''))===1
        && ($column['IS_NULLABLE']??'')==='NO';
}

/** Pure decision function, also used by synthetic fixtures. */
function bh_identity_repair_decision(string $table,array $metadata,array $counts): array {
    $targets=bh_identity_repair_targets();
    if(!isset($targets[$table])) throw new InvalidArgumentException('Unsupported identity repair table');
    $keys=$targets[$table];$reasons=[];$proposal=null;
    $manual=in_array($table,['bh_organisers','bh_sessions','bh_users'],true);
    if($manual) $reasons[]='Manual identity and relationship reconciliation required; never renumber or merge automatically.';
    if(($metadata['TABLE_TYPE']??'')!=='BASE TABLE'||strcasecmp((string)($metadata['ENGINE']??''),'InnoDB')!==0) $reasons[]='Expected an InnoDB base table.';
    foreach($keys as $key) {
        $column=$metadata['columns'][$key]??[];
        if(!bh_identity_repair_unsigned_bigint($column)) $reasons[]=$key.' has an unfamiliar or nullable definition.';
    }
    if(!isset($counts['rows'],$counts['invalid'],$counts['duplicate_or_null'])||$counts['invalid']!==0||$counts['duplicate_or_null']!==0) $reasons[]='Non-positive/null or nonunique identities detected, or counts unavailable.';
    if(($metadata['dependencies']??-1)!==0||($metadata['triggers']??-1)!==0) $reasons[]='Visible foreign-key dependencies or triggers need review; metadata may be incomplete.';
    $primary=$metadata['primary']??null;
    $currentAuto=strtolower((string)($metadata['columns']['id']['EXTRA']??''))==='auto_increment';
    $already=$primary===$keys&&(count($keys)>1||$currentAuto);
    if($primary!==[]&&!$already) $reasons[]='Existing primary key needs explicit review; do not replace it.';
    if(!$already) {
        foreach($keys as $key) {
            $column=$metadata['columns'][$key]??[];
            if(($column['EXTRA']??null)!==''||($column['COLUMN_DEFAULT']??null)!==null||($column['COLUMN_COMMENT']??null)!=='') $reasons[]=$key.' has extra/default/comment attributes; preserve via separate review.';
        }
        if(($metadata['auto_increment_columns']??-1)!==0) $reasons[]='Another generated identity exists or could not be checked.';
    }
    if(!$reasons&&!$already) {
        $proposal=count($keys)===1
            ? 'ALTER TABLE `'.$table.'` ADD PRIMARY KEY (`id`), MODIFY COLUMN `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT;'
            : 'ALTER TABLE `'.$table.'` ADD PRIMARY KEY (`activity_id`,`venue_id`);';
    }
    return ['table'=>$table,'status'=>$reasons?'blocked':($already?'already_keyed':'review_candidate'),
        'counts'=>$counts,'reasons'=>$reasons,'proposed_sql'=>$proposal];
}

/** Only explicit fixed table names and metadata/count SELECTs. No row values returned. */
function bh_identity_repair_plan(PDO $db): array {
    $out=[];
    foreach(bh_identity_repair_targets() as $table=>$keys) {
        $q=$db->prepare('SELECT TABLE_TYPE,ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);$meta=$q->fetch(PDO::FETCH_ASSOC)?:[];
        if(($meta['TABLE_TYPE']??'')!=='BASE TABLE'||strcasecmp((string)($meta['ENGINE']??''),'InnoDB')!==0) {
            $out[]=bh_identity_repair_decision($table,$meta,[]);continue;
        }
        $q=$db->prepare('SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLUMN_COMMENT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);$meta['columns']=array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'COLUMN_NAME');
        $meta['auto_increment_columns']=count(array_filter($meta['columns'],static fn($c)=>str_contains(strtolower((string)$c['EXTRA']),'auto_increment')));
        $q=$db->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX");
        $q->execute([$table]);$meta['primary']=$q->fetchAll(PDO::FETCH_COLUMN);
        $q=$db->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE (TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME IS NOT NULL) OR (REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=?)');
        $q->execute([$table,$table]);$meta['dependencies']=(int)$q->fetchColumn();
        $q=$db->prepare('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TRIGGERS WHERE EVENT_OBJECT_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE=?');
        $q->execute([$table]);$meta['triggers']=(int)$q->fetchColumn();
        $counts=[];
        if(!array_diff($keys,array_keys($meta['columns']))) {
            $cols=implode(',',array_map(static fn($k)=>'`'.$k.'`',$keys));
            $bad=implode(' OR ',array_map(static fn($k)=>'`'.$k.'` IS NULL OR `'.$k.'`<=0',$keys));
            $row=$db->query('SELECT COUNT(*) AS rows_count, COALESCE(SUM('.$bad.'),0) AS invalid, COUNT(*)-COUNT(DISTINCT '.$cols.') AS duplicate_or_null FROM `'.$table.'`')->fetch(PDO::FETCH_ASSOC);
            $counts=['rows'=>(int)$row['rows_count'],'invalid'=>(int)$row['invalid'],'duplicate_or_null'=>(int)$row['duplicate_or_null']];
        }
        $out[]=bh_identity_repair_decision($table,$meta,$counts);
    }
    return $out;
}
