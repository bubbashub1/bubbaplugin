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
    $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $report = [];
    foreach ($wanted as $table) {
        $report[$table] = ['exists' => in_array($table, $tables, true), 'columns' => []];
        if (!$report[$table]['exists']) continue;
        foreach ($db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $report[$table]['columns'][] = [
                'name' => (string)$column['Field'], 'type' => (string)$column['Type'],
                'nullable' => $column['Null'] === 'YES', 'key' => (string)$column['Key']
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
        'activity_price' => in_array('price_from',$activities,true),
        'explicit_free_flag' => in_array('is_free',$activities,true),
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
        $modern = 's.activity_id=a.id AND EXISTS (SELECT 1 FROM bh_venues v WHERE v.id=s.venue_id)';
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
    foreach (['bh_listing_check_runs','bh_listing_check_findings'] as $table) {
        foreach ($report[$table]['columns']??[] as $column) {
            if ($column['name']==='check_type' && str_starts_with(strtolower($column['type']),'enum(') && !str_contains(strtolower($column['type']),"'research'")) {
                $missing[]=$table.'.check_type does not support research';
            }
        }
    }
    return ['schema_compatible'=>!$missing,'issues'=>$missing,'relationships'=>$relations];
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
