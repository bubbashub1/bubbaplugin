<?php
declare(strict_types=1);

/**
 * Inspect the existing directory, never install or change it. Only schema
 * metadata is read from the same PDO used by the public Activity API.
 */
function bh_listing_directory_schema(PDO $db): array
{
    $wanted = [
        'bh_activities', 'bh_organisers', 'bh_venues', 'bh_activity_venues',
        'bh_activity_schedules', 'bh_sessions',
        'bh_listing_checker_settings', 'bh_listing_discovery_terms',
        'bh_listing_check_runs', 'bh_listing_check_queue', 'bh_listing_check_findings',
    ];
    $metadata = $db->query('SELECT TABLE_NAME,TABLE_TYPE,ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC);
    $tables = array_column($metadata, null, 'TABLE_NAME');
    $report = [];
    foreach ($wanted as $table) {
        $report[$table] = ['exists' => isset($tables[$table]), 'table_type' => $tables[$table]['TABLE_TYPE'] ?? null, 'engine' => $tables[$table]['ENGINE'] ?? null, 'columns' => []];
        if (!$report[$table]['exists']) continue;
        foreach ($db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $report[$table]['columns'][] = [
                'name' => (string)$column['Field'], 'type' => (string)$column['Type'],
                'nullable' => $column['Null'] === 'YES', 'key' => (string)$column['Key'], 'extra' => (string)$column['Extra']
            ];
        }
    }
    return $report;
}

function bh_listing_schema_columns(array $report, string $table): array
{
    return array_column($report[$table]['columns'] ?? [], 'name');
}

function bh_listing_schema_has(array $columns, array $fields): bool
{
    return !array_diff($fields, $columns);
}

/** Identify supported relationship layouts without assuming missing tables need creating. */
function bh_listing_directory_relationships(array $report): array
{
    $activities = bh_listing_schema_columns($report, 'bh_activities');
    $organisers = bh_listing_schema_columns($report, 'bh_organisers');
    $venues = bh_listing_schema_columns($report, 'bh_venues');
    $links = bh_listing_schema_columns($report, 'bh_activity_venues');
    $schedules = bh_listing_schema_columns($report, 'bh_activity_schedules');
    $sessions = bh_listing_schema_columns($report, 'bh_sessions');
    return [
        'activities' => bh_listing_schema_has($activities, ['id','title']),
        'organisers' => bh_listing_schema_has($activities, ['organiser_id']) && bh_listing_schema_has($organisers, ['id','organisation_name']),
        'direct_venues' => bh_listing_schema_has($venues, ['id','activity_id']),
        'linked_venues' => bh_listing_schema_has($venues, ['id']) && bh_listing_schema_has($links, ['activity_id','venue_id']),
        'activity_schedules' => bh_listing_schema_has($schedules, ['activity_id','venue_id','day_of_week','start_time']) && bh_listing_schema_has($venues, ['id']),
        'legacy_sessions' => bh_listing_schema_has($venues, ['id','activity_id']) && bh_listing_schema_has($sessions, ['venue_id','day_of_week','start_time']),
        'activity_price' => in_array('price_from',$activities,true)||in_array('price',$activities,true),
        'explicit_free_flag' => in_array('is_free',$activities,true)||in_array('price_type',$activities,true),
    ];
}

/** SQL projections used by the health checker, following api/activities.php:
 * schedules are owned by an activity; legacy sessions are venue-owned.
 * A shared venue link alone must NEVER associate its sessions with an activity.
 * Only use legacy sessions at a directly owned venue without a modern schedule
 * for that activity/venue. Expired schedules cannot satisfy current timetable.
 */
function bh_listing_schedule_projection(array $scheduleCols, array $sessionCols, array $venueCols): array
{
    $select = [];
    $hasModern = bh_listing_schema_has($scheduleCols, ['activity_id','venue_id','day_of_week','start_time']) && in_array('id',$venueCols,true);
    $hasLegacy = bh_listing_schema_has($sessionCols, ['venue_id','day_of_week','start_time']) && bh_listing_schema_has($venueCols,['id','activity_id']);
    if ($hasModern) {
        $modern = 's.activity_id=a.id AND (s.venue_id IS NULL OR EXISTS (SELECT 1 FROM bh_venues v WHERE v.id=s.venue_id))';
        if (in_array('active',$scheduleCols,true)) $modern .= ' AND s.active=1';
        $select[] = '(SELECT COUNT(*) FROM bh_activity_schedules s WHERE '.$modern.') AS active_schedule_count';
        $current = $modern;
        if (in_array('end_date',$scheduleCols,true)) {
            $select[] = '(SELECT MAX(s.end_date) FROM bh_activity_schedules s WHERE '.$modern.') AS schedule_end_date';
            $select[] = '(SELECT COUNT(*) FROM bh_activity_schedules s WHERE '.$modern.' AND s.end_date IS NULL) AS schedule_open_ended_count';
            $current .= ' AND (s.end_date IS NULL OR s.end_date>=CURDATE())';
        }
        $select[] = '(SELECT COUNT(*) FROM bh_activity_schedules s WHERE '.$current.' AND s.day_of_week IS NOT NULL AND s.start_time IS NOT NULL) AS current_schedule_count';
    }
    if ($hasLegacy) {
        $legacy = 'EXISTS (SELECT 1 FROM bh_venues v WHERE v.id=s.venue_id AND v.activity_id=a.id)';
        if (bh_listing_schema_has($scheduleCols,['activity_id','venue_id'])) {
            $legacy .= ' AND NOT EXISTS (SELECT 1 FROM bh_activity_schedules m WHERE m.activity_id=a.id AND m.venue_id=s.venue_id)';
        }
        if (in_array('end_date',$sessionCols,true)) $legacy .= ' AND (s.end_date IS NULL OR s.end_date>=CURDATE())';
        $select[] = '(SELECT COUNT(*) FROM bh_sessions s WHERE '.$legacy.' AND s.day_of_week IS NOT NULL AND s.start_time IS NOT NULL) AS current_session_count';
        if (in_array('price',$sessionCols,true)) {
            $select[] = '(SELECT COUNT(*) FROM bh_sessions s WHERE '.$legacy.' AND s.price IS NOT NULL AND s.price>=0) AS priced_session_count';
        }
    }
    return $select;
}

/** Public venue index: a direct venue created for a private draft must not
 * appear publicly before its activity is published. Keep public shared links. */
function bh_listing_public_venue_predicate(array $report): string
{
    $vc=bh_listing_schema_columns($report,'bh_venues');
    $ac=bh_listing_schema_columns($report,'bh_activities');
    $parts=[];
    if(in_array('status',$vc,true)) $parts[]="v.status='published'";
    if(in_array('activity_id',$vc,true)&&bh_listing_schema_has($ac,['id','status'])) {
        $published=["EXISTS (SELECT 1 FROM bh_activities a WHERE a.id=v.activity_id AND a.status='published')"];
        foreach(['bh_activity_venues','bh_activity_schedules'] as $table) {
            if(bh_listing_schema_has(bh_listing_schema_columns($report,$table),['activity_id','venue_id'])) {
                $published[]="EXISTS (SELECT 1 FROM ".$table." l JOIN bh_activities a ON a.id=l.activity_id WHERE l.venue_id=v.id AND a.status='published')";
            }
        }
        $parts[]='(v.activity_id IS NULL OR '.implode(' OR ',$published).')';
    }
    return $parts?' AND '.implode(' AND ',$parts):'';
}

/** Legacy installed enum cannot accept a research run/finding. */
function bh_listing_research_type_issues(array $report): array
{
    $issues=[];
    foreach (['bh_listing_check_runs','bh_listing_check_findings'] as $table) {
        $types=array_column($report[$table]['columns']??[], 'type', 'name');
        $type=strtolower((string)($types['check_type']??''));
        if (!str_contains($type,"'research'") && !preg_match('/^(?:varchar|char)\(([1-9][0-9]*)\)$/', $type, $m)) {
            $issues[]=$table.'.check_type does not support research';
        } elseif (isset($m[1]) && (int)$m[1]<8) {
            $issues[]=$table.'.check_type is too short for research';
        }
        unset($m);
    }
    return $issues;
}

/** Read compatibility does not imply safe directory writes. Views and missing
 * identities need explicit hosting verification; never guess or generate IDs. */
function bh_listing_directory_write_issues(array $report): array
{
    $issues=[];
    $identities=['bh_activities','bh_organisers','bh_venues','bh_activity_schedules','bh_sessions'];
    foreach (array_merge($identities,['bh_activity_venues','bh_listing_check_findings','bh_listing_checker_settings']) as $table) {
        $info=$report[$table]??[];
        if (empty($info['exists'])) continue;
        if (($info['table_type']??'')!=='BASE TABLE'||strcasecmp((string)($info['engine']??''),'InnoDB')!==0) {
            $issues[]=$table.' is not a verified InnoDB base table';
            continue;
        }
        if (in_array($table,$identities,true)) {
            $columns=array_column($info['columns']??[],null,'name');
            $id=$columns['id']??[];
            if (($id['key']??'')!=='PRI'||!str_contains(strtolower((string)($id['extra']??'')),'auto_increment')) {
                $issues[]=$table.'.id is not a verified auto-increment primary key';
            }
        }
    }
    return $issues;
}

/** A worker must not attach findings or cursor checkpoints to ambiguous record IDs.
 * Read-only directory pages remain available. Unique, non-null IDs are enough
 * for inspection; auto-increment is separately required for creating records. */
function bh_listing_worker_identity_issues(PDO $db): array
{
    $timetables=['bh_activity_schedules','bh_sessions'];
    $tables=array_merge(['bh_activities','bh_organisers','bh_venues','bh_listing_check_runs','bh_listing_check_findings','bh_listing_check_queue','bh_listing_discovery_terms'],$timetables);
    $in=implode(',',array_fill(0,count($tables),'?'));
    $q=$db->prepare('SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.$in.')');
    $q->execute($tables);
    $present=$q->fetchAll(PDO::FETCH_COLUMN);
    $q=$db->prepare("SELECT TABLE_NAME,IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (".$in.") AND COLUMN_NAME='id'");
    $q->execute($tables);
    $idColumns=$q->fetchAll(PDO::FETCH_KEY_PAIR);
    $q=$db->prepare("SELECT TABLE_NAME,INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (".$in.") AND NON_UNIQUE=0 GROUP BY TABLE_NAME,INDEX_NAME HAVING COUNT(*)=1 AND SUM(CASE WHEN COLUMN_NAME='id' AND SUB_PART IS NULL THEN 1 ELSE 0 END)=1");
    $q->execute($tables);
    $unique=$q->fetchAll(PDO::FETCH_COLUMN);
    $issues=[];
    if(!in_array('bh_activities',$present,true))$issues[]='bh_activities is missing';
    foreach($present as $table){
        // Some older read-only timetable layouts have no individual ID at all.
        // When an ID exists it must be safe; never treat a zero ID as a real record.
        if(in_array($table,$timetables,true)&&!array_key_exists($table,$idColumns))continue;
        if(($idColumns[$table]??'')!=='NO'||!in_array($table,$unique,true)){
            $issues[]=$table.'.id is not a verified unique non-null record identity';
            continue;
        }
        // Restrict to fixed allowlisted, indexed ID columns; return only a boolean,
        // not an identity value or record contents. This is an index range probe.
        if(in_array($table,$tables,true)&&$db->query('SELECT 1 FROM `'.$table.'` WHERE id<=0 LIMIT 1')->fetchColumn()!==false){
            $issues[]=$table.'.id contains an invalid non-positive identity';
        }
    }
    return $issues;
}

/** Metadata compatibility only. Does not establish privileges or deployment readiness. */
function bh_listing_directory_readiness(array $report): array
{
    $relations = bh_listing_directory_relationships($report);
    $missing = [];
    $required = [
        'bh_activities'=>['id','title','organiser_id','slug','status'],
        'bh_organisers'=>['id','organisation_name'],
        'bh_venues'=>['id'],
        'bh_listing_checker_settings'=>['setting_key','setting_value'],
        'bh_listing_discovery_terms'=>['id','term','term_group','regions_json','enabled','last_searched_at'],
        'bh_listing_check_runs'=>['id','check_type','status','started_at','finished_at','processed_count','error_count','summary_json'],
        'bh_listing_check_queue'=>['id','check_type','target_id','target_term_id','status','attempts','next_check_at','last_checked_at','last_error'],
        'bh_listing_check_findings'=>['id','check_type','activity_id','term_id','candidate_json','finding_type','confidence','source_url','checked_at','review_status','reviewed_at'],
    ];
    foreach ($required as $table=>$columns) {
        if (empty($report[$table]['exists'])) {$missing[]=$table.' (table not found in this connection)';continue;}
        $absent=array_diff($columns,bh_listing_schema_columns($report,$table));
        if ($absent) $missing[]=$table.' (columns: '.implode(', ',$absent).')';
    }
    if (!$relations['direct_venues'] && !$relations['linked_venues']) $missing[]='No supported activity-to-venue relationship';
    if (!$relations['activity_schedules'] && !$relations['legacy_sessions']) $missing[]='No supported activity-specific timetable relationship';
    $missing=array_merge($missing,bh_listing_research_type_issues($report));
    $writeIssues=bh_listing_directory_write_issues($report);
    return ['schema_compatible'=>!$missing,'issues'=>$missing,'relationships'=>$relations,
        'directory_write_compatible'=>!$missing&&!$writeIssues,'directory_write_issues'=>$writeIssues,
        'private_new_organiser_supported'=>bh_listing_schema_has(bh_listing_schema_columns($report,'bh_organisers'),['slug','status'])];
}

/** Compare the web and CLI target without revealing host, username or password. */
function bh_listing_directory_connection(PDO $db): array
{
    $target = $db->query('SELECT DATABASE() AS db_name, @@hostname AS host_name, @@port AS port')->fetch(PDO::FETCH_ASSOC);
    if (!$target || trim((string)$target['db_name']) === '') {
        throw new RuntimeException('No active directory database selected.');
    }
    return [
        'database'=>(string)$target['db_name'],
        'connection_fingerprint'=>substr(hash('sha256',json_encode([$target['host_name'],$target['port'],$target['db_name']],JSON_THROW_ON_ERROR)),0,24)
    ];
}
