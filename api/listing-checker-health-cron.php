<?php
declare(strict_types=1);
/**
 * CLI-only existing-listing checker. Run from server cron on a daily schedule.
 * Requires database/listing-checker-schema.sql. Never changes live listings.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/db.php';
require_once __DIR__.'/lib/listing-checker-cycle.php';
require_once __DIR__.'/lib/listing-directory-schema.php';
$db=bh_mysql();
$required=['bh_listing_checker_settings','bh_listing_check_queue','bh_listing_check_runs','bh_listing_check_findings'];
foreach($required as $table){$q=$db->query('SHOW TABLES LIKE '.$db->quote($table));if(!$q->fetchColumn()){fwrite(STDERR,"Migration required: apply database/listing-checker-schema.sql
");exit(2);}}
$settings=[];foreach($db->query('SELECT setting_key,setting_value FROM bh_listing_checker_settings')->fetchAll(PDO::FETCH_ASSOC) as $r)$settings[$r['setting_key']]=$r['setting_value'];
$get=static fn($k,$d='')=>(string)($settings[$k]??$d);
if($get('health_enabled','0')!=='1'){echo "Health checks disabled
";exit;}
if($get('health_paused','0')==='1'){echo "Health checks paused
";exit;}
$tz=new DateTimeZone($get('timezone','Europe/London'));$now=new DateTimeImmutable('now',$tz);
$days=json_decode($get('active_days','[1,2,3,4,5,6,7]'),true)?:[1,2,3,4,5,6,7];
if(!in_array((int)$now->format('N'),array_map('intval',$days),true)){echo "Not an active day
";exit;}
$start=$get('window_start','00:00');$end=$get('window_end','23:59');$clock=$now->format('H:i');
if(($start<=$end&&($clock<$start||$clock>$end))||($start>$end&&$clock>$end&&$clock<$start)){echo "Outside run window
";exit;}
$interval=24;
$lock=$db->query("SELECT GET_LOCK('bh_listing_checker_health',0)")->fetchColumn();if((int)$lock!==1){echo "Worker already running
";exit;}
$runId=0;
try{
 $settings=bh_listing_worker_settings($db);$get=static fn($k,$d='')=>(string)($settings[$k]??$d);
 $now=new DateTimeImmutable('now',new DateTimeZone($get('timezone','Europe/London')));
 if(!bh_listing_worker_window_allowed($settings,'health',$now)){echo "Health worker disabled, paused or outside run window\n";return;}
 if(bh_listing_worker_identity_issues($db)){fwrite(STDERR,"Listing Checker blocked: database record IDs are not verified. Requests, cursor and run history unchanged.\n");return;}
 try{$manualTarget=bh_listing_manual_health_target($settings);}catch(InvalidArgumentException $e){
  bh_listing_save_setting($db,'health_manual_target_id','0');
  fwrite(STDERR,"Invalid individual health check target; cleared without processing a batch\n");return;
 }
 if(!$manualTarget&&!bh_listing_claim_day($db,'health',$now)){echo "Not due or worker disabled/paused\n";return;}
 $cols=$db->query("SHOW COLUMNS FROM bh_activities")->fetchAll(PDO::FETCH_COLUMN);if(!$cols||!in_array('id',$cols,true))throw new RuntimeException('bh_activities table unavailable');
 $tableNames=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$tableSet=array_fill_keys($tableNames,true);
 $columnsFor=static function(string $table) use($db,$tableSet): array {return isset($tableSet[$table])?$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN):[];};
 $orgCols=$columnsFor('bh_organisers');
 $venueCols=$columnsFor('bh_venues');
 $linkCols=$columnsFor('bh_activity_venues');
 $scheduleCols=$columnsFor('bh_activity_schedules');
 $sessionCols=$columnsFor('bh_sessions');
 $hasOrg=in_array('organiser_id',$cols,true)&&in_array('id',$orgCols,true);
 $hasVenueLink=in_array('activity_id',$linkCols,true)&&in_array('venue_id',$linkCols,true)&&in_array('id',$venueCols,true);
 $hasDirectVenue=in_array('activity_id',$venueCols,true)&&in_array('id',$venueCols,true);
 $hasSchedules=in_array('activity_id',$scheduleCols,true)&&in_array('id',$scheduleCols,true);
 // INSERT IGNORE discovers newly-created listings; existing queue rows are retained for recurring checks.
 if(!$manualTarget)$db->exec("INSERT IGNORE INTO bh_listing_check_queue(check_type,target_id,target_term_id,status,next_check_at) SELECT 'health',id,0,'pending',NOW() FROM bh_activities");
 $q=$db->prepare("INSERT INTO bh_listing_check_runs(check_type,status,started_at) VALUES('health','running',NOW())");$q->execute();$runId=(int)$db->lastInsertId();
 $limit=max(1,min(100,(int)$get('batch_size','30')));$runtime=max(30,min(600,(int)$get('max_runtime_seconds','240')));$deadline=microtime(true)+$runtime;
 $titleExpr=in_array('title',$cols,true)?"COALESCE(a.title,'')":"''";
 [$cursorTitle,$cursorId]=bh_listing_cursor($settings,'health');
 if($manualTarget){$queue=bh_listing_health_one_queue($db,$manualTarget);}else{
 $due=$db->prepare("SELECT q.id,q.target_id,".$titleExpr." AS cursor_title FROM bh_listing_check_queue q LEFT JOIN bh_activities a ON a.id=q.target_id WHERE q.check_type='health' AND q.status IN('pending','failed') AND (q.next_check_at IS NULL OR q.next_check_at<=NOW()) ORDER BY CASE WHEN ".$titleExpr.">? OR (".$titleExpr."=? AND q.target_id>?) THEN 0 ELSE 1 END,".$titleExpr.",q.target_id LIMIT ".$limit);
 $due->execute([$cursorTitle,$cursorTitle,$cursorId]);$queue=$due->fetchAll(PDO::FETCH_ASSOC);
 }
 $fields=['title','description','short_description','category','age_range','booking_url','facebook_url','instagram_url','image_path','start_date','end_date','next_session_date','price_from','price','price_type','is_free','updated_at'];
 $select=['a.id'];foreach($fields as $f)if(in_array($f,$cols,true))$select[]='a.`'.$f.'`';
 $fallbacks=[
  'website'=>['activity'=>'website','organiser'=>'website'],
  'contact_email'=>['activity'=>'contact_email','organiser'=>'email'],
  'contact_phone'=>['activity'=>'contact_phone','organiser'=>'phone'],
  'town'=>['activity'=>'town','venue'=>'town'],
  'region'=>['activity'=>'region','venue'=>'region'],
  'postcode'=>['activity'=>'postcode','venue'=>'postcode'],
  'address'=>['activity'=>'address','venue'=>'address']
 ];
 foreach($fallbacks as $alias=>$sources){
  $parts=[];
  if(isset($sources['activity'])&&in_array($sources['activity'],$cols,true))$parts[]="NULLIF(TRIM(a.`".$sources['activity']."`),'')";
  if(isset($sources['organiser'])&&$hasOrg&&in_array($sources['organiser'],$orgCols,true))$parts[]="NULLIF(TRIM(o.`".$sources['organiser']."`),'')";
  if(isset($sources['venue'])&&in_array('id',$venueCols,true)&&($hasVenueLink||$hasDirectVenue)&&(in_array($sources['venue'],$venueCols,true)||($alias==='address'&&in_array('address_line_1',$venueCols,true)))){
   $column=$sources['venue'];
   $venueValue=$alias==='address'&&in_array('address_line_1',$venueCols,true)?(in_array('address',$venueCols,true)?"COALESCE(NULLIF(TRIM(v.address),''),NULLIF(TRIM(v.address_line_1),''))":"NULLIF(TRIM(v.address_line_1),'')"):"NULLIF(TRIM(v.`".$column."`),'')";
   $venueParts=[];
   if($hasVenueLink){$sort=in_array('is_primary',$linkCols,true)?'av.is_primary DESC,av.venue_id':'av.venue_id';$venueParts[]="(SELECT ".$venueValue." FROM bh_activity_venues av INNER JOIN bh_venues v ON v.id=av.venue_id WHERE av.activity_id=a.id ORDER BY ".$sort." LIMIT 1)";}
   if($hasDirectVenue)$venueParts[]="(SELECT ".$venueValue." FROM bh_venues v WHERE v.activity_id=a.id ORDER BY v.id LIMIT 1)";
   if($venueParts)$parts[]='NULLIF(COALESCE('.implode(',',$venueParts)."),'')";
  }
  if($parts)$select[]='COALESCE('.implode(',',$parts).') AS `'.$alias.'`';
 }
 // Match the public directory: modern schedules first, direct-owned legacy venues only.
 $select=array_merge($select,bh_listing_schedule_projection($scheduleCols,$sessionCols,$venueCols));
 $read=$db->prepare('SELECT '.implode(',',$select).' FROM bh_activities a'.($hasOrg?' LEFT JOIN bh_organisers o ON o.id=a.organiser_id':'').' WHERE a.id=?');
 // Refresh an existing matching finding instead of creating duplicate review items on every scheduled pass.
 $findExisting=$db->prepare("SELECT id FROM bh_listing_check_findings WHERE check_type='health' AND activity_id=? AND finding_type=? ORDER BY id LIMIT 1");
 $refreshFinding=$db->prepare("UPDATE bh_listing_check_findings SET candidate_json=?,confidence=100,checked_at=NOW(),review_status=IF(review_status='resolved','new',review_status),reviewed_at=IF(review_status='resolved',NULL,reviewed_at) WHERE id=?");
 $insertFinding=$db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,candidate_json,finding_type,confidence,checked_at,review_status) VALUES('health',?,?,?,100,NOW(),'new')");
 $detectedTypes=[];
 $record=static function(int $activityId,string $type,array $data) use($findExisting,$refreshFinding,$insertFinding,&$detectedTypes): void {
   $detectedTypes[$type]=true;
   $json=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
   $findExisting->execute([$activityId,$type]);$existing=$findExisting->fetchColumn();
   if($existing){$refreshFinding->execute([$json,(int)$existing]);return;}
   $insertFinding->execute([$activityId,$json,$type]);
 };
 // A successful check is re-queued for the configured interval. Failures use bounded exponential backoff.
 $markDone=$db->prepare("UPDATE bh_listing_check_queue SET status='pending',attempts=0,last_checked_at=NOW(),last_error=NULL,next_check_at=DATE_ADD(NOW(), INTERVAL ".$interval." HOUR) WHERE id=?");
 $markFailed=$db->prepare("UPDATE bh_listing_check_queue SET status='failed',attempts=attempts+1,last_error=?,next_check_at=DATE_ADD(NOW(), INTERVAL LEAST(24,POW(2,LEAST(attempts,4))) HOUR) WHERE id=?");
 $markSkipped=$db->prepare("UPDATE bh_listing_check_queue SET status='skipped',attempts=attempts+1,last_error=?,next_check_at=NULL WHERE id=?");
 $staleAfterDays=max(30,min(1095,(int)$get('stale_after_days','180')));
 $done=0;$errors=0;$skipped=$manualTarget&&!$queue?1:0;
 foreach($queue as $item){
  if(microtime(true)>$deadline)break;
  $qid=(int)$item['id'];$aid=(int)$item['target_id'];
  if(!$manualTarget)bh_listing_checkpoint($db,'health',(string)$item['cursor_title'],$aid);
  try{
   $read->execute([$aid]);$row=$read->fetch(PDO::FETCH_ASSOC);
   if(!$row){$markSkipped->execute(['Activity no longer exists',$qid]);$skipped++;continue;}
   $detectedTypes=[];
   $checks=['description'=>['description','short_description'],'website'=>['website'],'booking_link'=>['booking_url'],'email'=>['contact_email'],'telephone'=>['contact_phone'],'facebook'=>['facebook_url'],'instagram'=>['instagram_url'],'age_range'=>['age_range'],'category'=>['category'],'location'=>['town','address'],'postcode'=>['postcode'],'image'=>['image_path']];
   $fallbackSupport=[
    'website'=>in_array('website',$cols,true)||($hasOrg&&in_array('website',$orgCols,true)),
    'email'=>in_array('contact_email',$cols,true)||($hasOrg&&in_array('email',$orgCols,true)),
    'telephone'=>in_array('contact_phone',$cols,true)||($hasOrg&&in_array('phone',$orgCols,true)),
    'location'=>in_array('town',$cols,true)||in_array('address',$cols,true)||(($hasVenueLink||$hasDirectVenue)&&array_intersect(['town','address','address_line_1'],$venueCols)),
    'postcode'=>in_array('postcode',$cols,true)||(in_array('postcode',$venueCols,true)&&($hasVenueLink||$hasDirectVenue))
   ];
   foreach($checks as $type=>$keys){
    // Assess fallback fields only when the real organiser/venue source is available.
    $availableKeys=isset($fallbackSupport[$type])?($fallbackSupport[$type]?($type==='location'?array_values(array_filter($keys,static fn($key)=>array_key_exists($key,$row))):[$keys[0]]):[]):array_values(array_filter($keys,static fn($key)=>in_array($key,$cols,true)));
    if(!$availableKeys)continue;
    $present=false;foreach($availableKeys as $key)if(trim((string)($row[$key]??''))!=='')$present=true;
    if(!$present)$record($aid,'missing_'.$type,['field'=>$type,'checked_columns'=>$availableKeys]);
   }
   $invalidUrls=[];
   foreach(['website','booking_url','facebook_url','instagram_url'] as $key){if(!array_key_exists($key,$row))continue;$v=trim((string)($row[$key]??''));if($v!==''&&!filter_var($v,FILTER_VALIDATE_URL))$invalidUrls[$key]=$v;}
   if($invalidUrls)$record($aid,'invalid_url',['fields'=>$invalidUrls]);
   if(array_key_exists('contact_email',$row)){$email=trim((string)($row['contact_email']??''));if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))$record($aid,'invalid_email',['field'=>'contact_email']);}
   $phone=trim((string)($row['contact_phone']??''));
   if($phone!==''&&!bh_listing_telephone_valid($phone))$record($aid,'invalid_telephone',['field'=>'contact_phone']);
   if(array_key_exists('postcode',$row)){$postcode=trim((string)($row['postcode']??''));if($postcode!==''&&!preg_match('/^[A-Z]{1,2}[0-9][A-Z0-9]?\\s*[0-9][A-Z]{2}$/i',$postcode))$record($aid,'invalid_postcode',['field'=>'postcode','value'=>$postcode]);}
   foreach(['end_date','next_session_date'] as $key){if(!in_array($key,$cols,true))continue;$v=trim((string)($row[$key]??''));if($v!==''&&strtotime($v)!==false&&strtotime($v)<strtotime('today')){$record($aid,'past_session_date',['field'=>$key,'value'=>$v]);break;}}
   if(bh_listing_price_missing($row)===true)$record($aid,'missing_price',['field'=>'price_from','note'=>'No price recorded on the activity or current sessions. Free activities may use zero.']);
   if(bh_listing_timetable_missing($row)===true)$record($aid,'missing_timetable',['field'=>'timetable','note'=>'No current recurring session or active schedule recorded.']);
   $activeSchedules=(int)($row['active_schedule_count']??0);$openEndedSchedules=(int)($row['schedule_open_ended_count']??0);$lastScheduleDate=trim((string)($row['schedule_end_date']??''));
   if($activeSchedules>0&&$openEndedSchedules===0&&$lastScheduleDate!==''&&strtotime($lastScheduleDate)!==false&&strtotime($lastScheduleDate)<strtotime('today'))$record($aid,'expired_active_schedules',['active_schedule_count'=>$activeSchedules,'latest_end_date'=>$lastScheduleDate]);
   $updated=trim((string)($row['updated_at']??''));if($updated!==''&&strtotime($updated)!==false&&strtotime($updated)<strtotime('-'.$staleAfterDays.' days'))$record($aid,'stale_listing',['field'=>'updated_at','value'=>$updated,'stale_after_days'=>$staleAfterDays]);
   if(in_array('title',$cols,true)){
    $otherTown=in_array('town',$cols,true)?"NULLIF(b.town,'')":'NULL';
    if(in_array('town',$venueCols,true)&&$hasVenueLink){
     $venueOrder=in_array('is_primary',$linkCols,true)?'av2.is_primary DESC,av2.venue_id':'av2.venue_id';
     $otherTown="COALESCE(".$otherTown.",(SELECT v2.town FROM bh_activity_venues av2 INNER JOIN bh_venues v2 ON v2.id=av2.venue_id WHERE av2.activity_id=b.id ORDER BY ".$venueOrder." LIMIT 1))";
    }
    if(in_array('town',$venueCols,true)&&$hasDirectVenue){
     $otherTown="COALESCE(".$otherTown.",(SELECT v2.town FROM bh_venues v2 WHERE v2.activity_id=b.id ORDER BY v2.id LIMIT 1))";
    }
    $currentTown=trim((string)($row['town']??''));
    if($currentTown!==''){
     $d=$db->prepare("SELECT b.id FROM bh_activities b WHERE b.id<>? AND LOWER(TRIM(b.title))=LOWER(TRIM(?)) AND LOWER(TRIM(COALESCE(".$otherTown.",'')))=LOWER(TRIM(?)) LIMIT 1");
     $d->execute([$aid,(string)($row['title']??''),$currentTown]);
     if($d->fetchColumn())$record($aid,'possible_duplicate',['title'=>$row['title']??'','town'=>$currentTown]);
    }
   }
   // Resolve only outstanding checker findings that this successful pass no longer detects.
   // Preserve every explicit admin decision (approved/rejected/correct/incorrect).
   $knownTypes=['missing_description','missing_website','missing_booking_link','missing_email','missing_telephone','missing_facebook','missing_instagram','missing_age_range','missing_category','missing_location','missing_postcode','missing_image','invalid_url','invalid_email','invalid_telephone','invalid_postcode','past_session_date','stale_listing','possible_duplicate','expired_active_schedules'];
   if(bh_listing_price_missing($row)!==null)$knownTypes[]='missing_price';
   if(bh_listing_timetable_missing($row)!==null)$knownTypes[]='missing_timetable';
   $resolve=$db->prepare("UPDATE bh_listing_check_findings SET review_status='resolved',reviewed_at=NOW() WHERE check_type='health' AND activity_id=? AND review_status IN('new','follow_up') AND finding_type=?");
   foreach($knownTypes as $knownType){if(!isset($detectedTypes[$knownType]))$resolve->execute([$aid,$knownType]);}
   $markDone->execute([$qid]);$done++;
  }catch(Throwable $e){$errors++;$markFailed->execute([substr($e->getMessage(),0,900),$qid]);}
 }
 $remaining=(int)$db->query("SELECT COUNT(*) FROM bh_activities a LEFT JOIN bh_listing_check_queue q ON a.id=q.target_id AND q.check_type='health' AND q.target_term_id=0 WHERE q.last_checked_at IS NULL")->fetchColumn();
 $summary=json_encode(['processed'=>$done,'skipped'=>$skipped,'errors'=>$errors,'remaining'=>$remaining,'remaining_first_check'=>$remaining,'manual_target_id'=>$manualTarget?:null,'next_check_hours'=>$interval]);
 $finish=$db->prepare("UPDATE bh_listing_check_runs SET status='completed',finished_at=NOW(),processed_count=?,error_count=?,summary_json=? WHERE id=?");$finish->execute([$done,$errors,$summary,$runId]);
 // Only clear after the requested run has a recorded terminal result. Preserve batch and cursor settings.
 if($manualTarget&&($done+$errors+$skipped)>0)bh_listing_save_setting($db,'health_manual_target_id','0');
 echo $summary."
";
}catch(Throwable $e){if($runId){$s=$db->prepare("UPDATE bh_listing_check_runs SET status='failed',finished_at=NOW(),summary_json=? WHERE id=?");$s->execute([json_encode(['error'=>$e->getMessage()]),$runId]);}error_log('Listing checker: '.$e->getMessage());fwrite(STDERR,"Worker failed; see PHP error log
");exit(1);}
finally{$db->query("SELECT RELEASE_LOCK('bh_listing_checker_health')");}

