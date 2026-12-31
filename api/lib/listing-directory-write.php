<?php
declare(strict_types=1);

require_once __DIR__.'/listing-directory-schema.php';
require_once __DIR__.'/listing-research-approval.php';

/** All writes are explicit admin actions on existing transactional directory tables. */
function bh_listing_require_transactional(PDO $db, array $tables): void
{
    if (!$db->inTransaction()) throw new LogicException('Directory writes require a transaction.');
    $tables=array_values(array_unique($tables));
    $q=$db->prepare('SELECT TABLE_NAME,ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count($tables),'?')).')');
    $q->execute($tables);
    $engines=$q->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($tables as $table) {
        if (strcasecmp((string)($engines[$table]??''),'InnoDB')!==0) throw new DomainException('Cannot safely save: '.$table.' is unavailable or not transactional.');
        if(in_array($table,['bh_activities','bh_organisers','bh_venues','bh_activity_schedules','bh_sessions','bh_listing_check_findings'],true)){
            $idx=$db->prepare("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 GROUP BY INDEX_NAME HAVING COUNT(*)=1 AND SUM(CASE WHEN COLUMN_NAME='id' AND SUB_PART IS NULL THEN 1 ELSE 0 END)=1");
            $idx->execute([$table]);
            if(!$idx->fetchColumn())throw new DomainException('Cannot safely save: '.$table.' has no verified unique record ID.');
        }
    }
}

function bh_listing_directory_text(array $input,string $name,int $max): string
{
    $raw=$input[$name]??'';
    if (!is_string($raw)) throw new InvalidArgumentException('Invalid '.$name.'.');
    $value=trim($raw);
    if (strlen($value)>$max||preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$value)) throw new InvalidArgumentException('Invalid or too long: '.$name.'.');
    return $value;
}

function bh_listing_discovery_draft_input(array $input): array
{
    $draft=[];
    foreach (['title'=>190,'description'=>6000,'category'=>120,'age_range'=>255,'website'=>500,'booking_url'=>500,'price_from'=>10,'organiser_name'=>190,'organiser_website'=>255,'venue_name'=>190,'venue_address'=>500,'venue_town'=>120,'venue_region'=>120,'venue_postcode'=>20] as $field=>$length) {
        $draft[$field]=bh_listing_directory_text($input,$field,$length);
    }
    if ($draft['title']==='') throw new InvalidArgumentException('Enter an activity title.');
    foreach (['website','booking_url','price_from'] as $field) if ($draft[$field]!=='') $draft[$field]=bh_listing_approval_value($field,$draft[$field]);
    if ($draft['organiser_website']!=='') $draft['organiser_website']=bh_listing_approval_value('website',$draft['organiser_website']);
    if ($draft['venue_postcode']!=='') $draft['venue_postcode']=strtoupper(bh_listing_approval_value('postcode',$draft['venue_postcode']));
    $rawId=$input['organiser_id']??'';
    if ($rawId===''||$rawId===null||$rawId===0||$rawId==='0') $draft['organiser_id']=0;
    else {
        $id=filter_var($rawId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false) throw new InvalidArgumentException('Invalid organiser selection.');
        $draft['organiser_id']=(int)$id;
    }
    if ($draft['organiser_id']&&$draft['organiser_name']!=='') throw new InvalidArgumentException('Choose an existing organiser or enter a new organiser, not both.');
    if ($draft['organiser_website']!==''&&$draft['organiser_name']==='') throw new InvalidArgumentException('An organiser website can only be set when explicitly creating a new organiser.');
    return $draft;
}

function bh_listing_insert_directory_row(PDO $db,string $table,array $values): int
{
    // Table names and keys are constructed by the callers below, never user input.
    if (!in_array($table,['bh_activities','bh_organisers','bh_venues','bh_sessions','bh_activity_schedules'],true)) throw new LogicException('Unsupported directory table.');
    $meta=$db->prepare("SELECT EXTRA FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME='id'");
    $meta->execute([$table]);
    if(!str_contains(strtolower((string)$meta->fetchColumn()),'auto_increment'))throw new DomainException('Cannot safely create: '.$table.' has no verified auto-generated ID.');
    $columns=implode(',',array_map(static fn($key)=>"`".$key."`",array_keys($values)));
    $q=$db->prepare('INSERT INTO `'.$table.'` ('.$columns.') VALUES ('.implode(',',array_fill(0,count($values),'?')).')');
    $q->execute(array_values($values));
    $id=(int)$db->lastInsertId();
    if ($id<1) throw new DomainException('No directory record ID was generated. No changes saved.');
    return $id;
}

function bh_listing_insert_private_draft(PDO $db,string $table,array $values): int
{
    $values['status']='draft';
    $id=bh_listing_insert_directory_row($db,$table,$values);
    $q=$db->prepare('SELECT status FROM `'.$table.'` WHERE id=?');
    $q->execute([$id]);
    if ((string)$q->fetchColumn()!=='draft') throw new DomainException('This database does not support an unpublished draft in '.$table.'.');
    return $id;
}

/** The finding must already be locked. Never edit an existing organiser or venue. */
function bh_listing_create_discovery_draft(PDO $db,int $findingId,array $draft): array
{
    $schema=bh_listing_directory_schema($db);
    $activities=bh_listing_schema_columns($schema,'bh_activities');
    $organisers=bh_listing_schema_columns($schema,'bh_organisers');
    $venues=bh_listing_schema_columns($schema,'bh_venues');
    if (!bh_listing_schema_has($activities,['id','organiser_id','title','slug','status'])||!bh_listing_schema_has($organisers,['id','organisation_name'])) throw new DomainException('Current directory schema does not support draft creation.');
    $hasVenue=false;
    foreach (['venue_name','venue_address','venue_town','venue_region','venue_postcode'] as $field) if ($draft[$field]!=='') $hasVenue=true;
    if ($hasVenue && ($draft['venue_name']===''||$draft['venue_town']===''||($draft['venue_address']===''&&$draft['venue_postcode']===''))) throw new InvalidArgumentException('For a venue, enter its name, town and an address or postcode.');
    if ($hasVenue && (!bh_listing_schema_has($venues,['id','activity_id','town'])||(!in_array('venue_name',$venues,true)&&!in_array('name',$venues,true)))) throw new DomainException('This directory does not support a directly owned venue. Save the draft edits and review the venue through Activity Manager.');
    $tables=['bh_listing_check_findings','bh_activities','bh_organisers'];
    if ($hasVenue) $tables[]='bh_venues';
    bh_listing_require_transactional($db,$tables);

    $organiser=(int)$draft['organiser_id'];
    $newOrganiser=false;$retained=[];
    if ($organiser>0) {
        $q=$db->prepare('SELECT id FROM bh_organisers WHERE id=? FOR UPDATE');
        $q->execute([$organiser]);
        if (!$q->fetchColumn()) throw new DomainException('Selected organiser no longer exists.');
    } else {
        if ($draft['organiser_name']==='') throw new InvalidArgumentException('Choose an existing organiser or explicitly enter a new organiser name.');
        $q=$db->prepare('SELECT id FROM bh_organisers WHERE LOWER(TRIM(organisation_name))=LOWER(TRIM(?)) LIMIT 1 FOR UPDATE');
        $q->execute([$draft['organiser_name']]);
        if ($q->fetchColumn()) throw new DomainException('An organiser with that name already exists. Choose the existing organiser instead.');
        // The existing staging organiser table has no slug/status. Preserve the proposed organiser
        // in the review record rather than create a potentially public organiser.
        if(!bh_listing_schema_has($organisers,['slug','status'])){
            $nullable=false;
            foreach($schema['bh_activities']['columns'] as $col)if($col['name']==='organiser_id')$nullable=$col['nullable'];
            if(!$nullable)throw new DomainException('Choose an existing organiser; the current schema cannot create a private organiser or an unassigned draft.');
            $organiser=null;$retained[]='organiser_name';
            if($draft['organiser_website']!=='')$retained[]='organiser_website';
        }else{
        $data=['organisation_name'=>$draft['organiser_name'],'slug'=>'discovery-organiser-'.$findingId.'-'.bin2hex(random_bytes(6))];
        if ($draft['organiser_website']!=='') {
            if (!in_array('website',$organisers,true)) throw new DomainException('The organiser website column is not available; the evidence has been retained in the draft.');
            $data['website']=$draft['organiser_website'];
        }
        $organiser=bh_listing_insert_private_draft($db,'bh_organisers',$data);$newOrganiser=true;
        }
    }
    $q=$db->prepare('SELECT id FROM bh_activities WHERE organiser_id <=> ? AND LOWER(TRIM(title))=LOWER(TRIM(?)) LIMIT 1 FOR UPDATE');
    $q->execute([$organiser,$draft['title']]);
    if ($q->fetchColumn()) throw new DomainException('An activity with this title already exists for the selected organiser.');
    $values=['organiser_id'=>$organiser,'title'=>$draft['title'],'slug'=>'discovery-'.$findingId.'-'.bin2hex(random_bytes(6))];
    foreach (['description','category','age_range','website','booking_url','price_from'] as $field) {
        if ($draft[$field]==='') continue;
        if (in_array($field,$activities,true)) $values[$field]=$draft[$field]; else $retained[]=$field;
    }
    $activityId=bh_listing_insert_private_draft($db,'bh_activities',$values);
    $venueId=null;
    if ($hasVenue) {
        $data=['activity_id'=>$activityId,'town'=>$draft['venue_town']];
        // eWebAll has both the legacy venue_name and required modern name.
        foreach (['venue_name','name'] as $nameColumn) if(in_array($nameColumn,$venues,true)) $data[$nameColumn]=$draft['venue_name'];
        foreach (['address'=>'venue_address','region'=>'venue_region','postcode'=>'venue_postcode'] as $column=>$field) {
            if ($draft[$field]==='') continue;
            if (!in_array($column,$venues,true)) throw new DomainException('Venue column '.$column.' is not available. No directory changes saved.');
            $data[$column]=$draft[$field];
        }
        $venueId=bh_listing_insert_directory_row($db,'bh_venues',$data);
    }
    return ['activity_id'=>$activityId,'organiser_id'=>$organiser,'created_organiser'=>$newOrganiser,'venue_id'=>$venueId,'retained_draft_fields'=>$retained];
}

/** Return proven direct, linked and activity-specific scheduled venues.
 * Do not infer ownership from a shared venue's legacy sessions. */
function bh_listing_review_venues(PDO $db,int $activityId,array $schema,bool $lock=false): array
{
    $vc=bh_listing_schema_columns($schema,'bh_venues');
    $lc=bh_listing_schema_columns($schema,'bh_activity_venues');
    $sc=bh_listing_schema_columns($schema,'bh_activity_schedules');
    $name=in_array('venue_name',$vc,true)?'venue_name':(in_array('name',$vc,true)?'name':null);
    if(!$name||!in_array('id',$vc,true))return [];
    $ids=[];
    foreach(['bh_venues'=>$vc,'bh_activity_venues'=>$lc,'bh_activity_schedules'=>$sc] as $table=>$cols){
        $column=$table==='bh_venues'?'id':'venue_id';
        if(!bh_listing_schema_has($cols,['activity_id',$column]))continue;
        $q=$db->prepare('SELECT `'.$column.'` FROM `'.$table.'` WHERE activity_id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$activityId]);foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id)if((int)$id>0)$ids[(int)$id]=(int)$id;
    }
    if(!$ids)return [];
    $fields=['id','`'.$name.'` AS venue_name',in_array('activity_id',$vc,true)?'activity_id':'NULL AS activity_id'];
    foreach(['town','postcode'] as $field)if(in_array($field,$vc,true))$fields[]=$field;
    $q=$db->prepare('SELECT '.implode(',',$fields).' FROM bh_venues WHERE id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY id'.($lock?' FOR UPDATE':''));
    $q->execute(array_values($ids));return $q->fetchAll(PDO::FETCH_ASSOC);
}

function bh_listing_reviewed_session_input(array $input): array
{
    if (($input['weekly_confirmed']??false)!==true) throw new InvalidArgumentException('Confirm that the source describes a weekly recurring session, not a one-off event.');
    $venue=filter_var($input['venue_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $day=filter_var($input['day_of_week']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>7]]);
    if ($venue===false||$day===false) throw new InvalidArgumentException('Choose a venue and weekday.');
    $start=bh_listing_directory_text($input,'start_time',5);$end=bh_listing_directory_text($input,'end_time',5);
    foreach ([$start,$end] as $time) if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time)) throw new InvalidArgumentException('Enter confirmed start and end times in 24-hour format.');
    if ($end<=$start) throw new InvalidArgumentException('End time must be later than start time on the same day.');
    $dates=[];
    foreach (['start_date','end_date'] as $field) {
        $date=bh_listing_directory_text($input,$field,10);
        if ($date!=='' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))) throw new InvalidArgumentException('Enter a valid session date.');
        $dates[$field]=$date!==''?$date:null;
    }
    if ($dates['start_date']&&$dates['end_date']&&$dates['end_date']<$dates['start_date']) throw new InvalidArgumentException('End date cannot be before start date.');
    if ($dates['end_date']&&$dates['end_date']<(new DateTimeImmutable('today',new DateTimeZone('Europe/London')))->format('Y-m-d')) throw new InvalidArgumentException('The session has already ended.');
    $minutes=static fn(string $time):int=>(int)substr($time,0,2)*60+(int)substr($time,3,2);
    return ['venue_id'=>(int)$venue,'day_of_week'=>(int)$day,'start_time'=>$start,'end_time'=>$end,'duration_minutes'=>$minutes($end)-$minutes($start),'frequency'=>'weekly','term_time_only'=>($input['term_time_only']??false)===true?1:0]+$dates;
}

/** Only for a locked, missing-timetable finding and locked activity. Append a single
 * confirmed weekly session; never delete, overwrite or assign another activity's sessions.
 */
function bh_listing_append_reviewed_session(PDO $db,int $activityId,array $session,bool $firstInBatch=true): array
{
    $schema=bh_listing_directory_schema($db);
    $venueCols=bh_listing_schema_columns($schema,'bh_venues');
    $scheduleCols=bh_listing_schema_columns($schema,'bh_activity_schedules');
    $legacyCols=bh_listing_schema_columns($schema,'bh_sessions');
    $relationships=bh_listing_directory_relationships($schema);
    if (!empty($schema['bh_activity_schedules']['exists'])&&!$relationships['activity_schedules']) throw new DomainException('The existing modern timetable table has an unsupported layout; no session will be added.');
    if (!$relationships['activity_schedules']&&!$relationships['legacy_sessions']) throw new DomainException('No supported activity timetable tables are available.');
    $tables=['bh_listing_check_findings','bh_activities','bh_venues'];
    if ($relationships['linked_venues']) $tables[]='bh_activity_venues';
    if ($relationships['activity_schedules']) $tables[]='bh_activity_schedules';
    if ($relationships['legacy_sessions']) $tables[]='bh_sessions';
    bh_listing_require_transactional($db,$tables);
    $venues=bh_listing_review_venues($db,$activityId,$schema,true);
    $selectedVenue=null;foreach($venues as $venue)if((int)$venue['id']===$session['venue_id'])$selectedVenue=$venue;
    if(!$selectedVenue)throw new DomainException('Selected venue is not part of this activity.');
    $directOwner=(int)($selectedVenue['activity_id']??0)===$activityId;
    $select=bh_listing_schedule_projection($scheduleCols,$legacyCols,$venueCols);
    if (!$select) throw new DomainException('Unable to check the existing timetable safely.');
    $q=$db->prepare('SELECT '.implode(',',$select).' FROM bh_activities a WHERE a.id=?');
    $q->execute([$activityId]);$current=$q->fetch(PDO::FETCH_ASSOC);
    if (!$current||($firstInBatch&&(int)($current['current_schedule_count']??0)+(int)($current['current_session_count']??0)>0)) throw new DomainException('This listing now has a current timetable. Review it in Activity Manager instead.');
    // The existing admin editor writes venue-owned bh_sessions. Use that path only
    // for a directly owned venue without modern rows, otherwise use activity schedules.
    $modernRows=false;
    if ($relationships['activity_schedules']) {
        $q=$db->prepare('SELECT 1 FROM bh_activity_schedules WHERE activity_id=? AND venue_id=? LIMIT 1 FOR UPDATE');
        $q->execute([$activityId,$session['venue_id']]);$modernRows=(bool)$q->fetchColumn();
    }
    if ($relationships['legacy_sessions']&&$directOwner&&!$modernRows) {
        $table='bh_sessions';$columns=$legacyCols;$values=[];
    } elseif ($relationships['activity_schedules']) {
        $table='bh_activity_schedules';$columns=$scheduleCols;$values=['activity_id'=>$activityId];
        if (in_array('active',$columns,true)) $values['active']=1;
    } else throw new DomainException('No safe timetable storage path for this venue.');
    if (!bh_listing_schema_has($columns,['id','venue_id','day_of_week','start_time','end_time'])) throw new DomainException('Timetable schema cannot store the confirmed start and end times.');
    foreach ($session as $field=>$value) {
        if (in_array($field,$columns,true)) $values[$field]=$value;
        elseif (($field==='term_time_only'&&$value===1)||in_array($field,['start_date','end_date'],true)&&$value!==null) throw new DomainException('Timetable schema cannot store the supplied '.$field.'.');
    }
    $id=bh_listing_insert_directory_row($db,$table,$values);
    return ['session_id'=>$id,'table'=>$table,'session'=>$session];
}


/** A missing timetable may contain several reviewer-confirmed recurring sessions.
 * Validate all rows first, then save atomically within the calling transaction. */
function bh_listing_append_reviewed_sessions(PDO $db,int $activityId,array $raw): array {
    if(!$db->inTransaction())throw new LogicException('Timetable approval requires a transaction.');
    if(!array_is_list($raw)||!$raw||count($raw)>20)throw new InvalidArgumentException('Confirm one to twenty weekly sessions.');
    $sessions=[];$keys=[];
    foreach($raw as $row){
        if(!is_array($row))throw new InvalidArgumentException('Invalid session row.');
        $session=bh_listing_reviewed_session_input($row);
        $key=implode('|',[$session['venue_id'],$session['day_of_week'],$session['start_time'],$session['end_time'],$session['start_date'],$session['end_date']]);
        if(isset($keys[$key]))throw new InvalidArgumentException('Duplicate weekly session. Remove the repeated row.');
        $keys[$key]=true;$sessions[]=$session;
    }
    $saved=[];
    foreach($sessions as $i=>$session)$saved[]=bh_listing_append_reviewed_session($db,$activityId,$session,$i===0);
    return $saved;
}
