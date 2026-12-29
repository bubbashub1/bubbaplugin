<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
require_once __DIR__.'/admin-session-guard.php';
function bh_lcr_reply(int $status,array $data): never { http_response_code($status); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE); exit; }
try {
 require_once __DIR__.'/db.php'; require_once __DIR__.'/lib/listing-research-approval.php'; require_once __DIR__.'/lib/listing-research-targets.php'; require_once __DIR__.'/lib/listing-discovery-identity.php'; require_once __DIR__.'/lib/listing-content-monitor.php'; require_once __DIR__.'/lib/listing-review-filters.php'; require_once __DIR__.'/lib/listing-review-version.php'; $db=bh_mysql();
 foreach(['bh_listing_check_findings','bh_activities'] as $table){$q=$db->query('SHOW TABLES LIKE '.$db->quote($table));if(!$q->fetchColumn())bh_lcr_reply(503,['ok'=>false,'error'=>'Listing Checker database migration is required.']);}
 $_SESSION['bh_listing_review_csrf']??=bin2hex(random_bytes(32));
 $method=$_SERVER['REQUEST_METHOD']??'GET';
 if($method==='GET'){
  $status=(string)($_GET['status']??'new');$allowed=['all','new','follow_up','approved','rejected','correct','incorrect','resolved'];
  if(!in_array($status,$allowed,true))$status='new';
  $limit=max(1,min(100,(int)($_GET['limit']??50)));$offset=max(0,min(100000,(int)($_GET['offset']??0)));
  $kind=bh_listing_review_kind((string)($_GET['kind']??'all'));$kindWhere=bh_listing_review_kind_where($kind);
  $where=' WHERE '.$kindWhere.($status==='all'?'':' AND f.review_status=?');
  $cols=$db->query('SHOW COLUMNS FROM bh_activities')->fetchAll(PDO::FETCH_COLUMN);
  $tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
  $venueCols=in_array('bh_venues',$tables,true)?$db->query('SHOW COLUMNS FROM bh_venues')->fetchAll(PDO::FETCH_COLUMN):[];
  $linkCols=in_array('bh_activity_venues',$tables,true)?$db->query('SHOW COLUMNS FROM bh_activity_venues')->fetchAll(PDO::FETCH_COLUMN):[];
  $title=in_array('title',$cols,true)?'a.title':'NULL';
  $townParts=[];$regionParts=[];
  if(in_array('town',$cols,true))$townParts[]="NULLIF(a.town,'')";
  if(in_array('region',$cols,true))$regionParts[]="NULLIF(a.region,'')";
  $hasLinkedVenue=in_array('id',$venueCols,true)&&in_array('activity_id',$linkCols,true)&&in_array('venue_id',$linkCols,true);
  $hasDirectVenue=in_array('id',$venueCols,true)&&in_array('activity_id',$venueCols,true);
  if($hasLinkedVenue){
   $sort=in_array('is_primary',$linkCols,true)?'av.is_primary DESC,av.venue_id':'av.venue_id';
   if(in_array('town',$venueCols,true))$townParts[]="(SELECT v.town FROM bh_activity_venues av INNER JOIN bh_venues v ON v.id=av.venue_id WHERE av.activity_id=a.id ORDER BY ".$sort." LIMIT 1)";
   if(in_array('region',$venueCols,true))$regionParts[]="(SELECT v.region FROM bh_activity_venues av INNER JOIN bh_venues v ON v.id=av.venue_id WHERE av.activity_id=a.id ORDER BY ".$sort." LIMIT 1)";
  }
  if($hasDirectVenue){
   if(in_array('town',$venueCols,true))$townParts[]="(SELECT v.town FROM bh_venues v WHERE v.activity_id=a.id ORDER BY v.id LIMIT 1)";
   if(in_array('region',$venueCols,true))$regionParts[]="(SELECT v.region FROM bh_venues v WHERE v.activity_id=a.id ORDER BY v.id LIMIT 1)";
  }
  $town=$townParts?'COALESCE('.implode(',',$townParts).')':'NULL';
  $region=$regionParts?'COALESCE('.implode(',',$regionParts).')':'NULL';
  $sql="SELECT f.id,f.check_type,f.activity_id,f.term_id,f.candidate_json,f.finding_type,f.confidence,f.source_url,f.checked_at,f.review_status,".$title." AS activity_title,".$town." AS activity_town,".$region." AS activity_region FROM bh_listing_check_findings f LEFT JOIN bh_activities a ON a.id=f.activity_id".$where." ORDER BY f.checked_at DESC,f.id DESC LIMIT ".$limit." OFFSET ".$offset;
  $stmt=$db->prepare($sql);$stmt->execute($status==='all'?[]:[$status]);$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
  $directorySchema=null;$venueOptions=[];$activityRows=[];
  foreach($rows as &$row){
   $row['review_version']=bh_listing_review_version($row);
   $row['candidate']=json_decode((string)$row['candidate_json'],true)?:[];
   $row['applicable_fields']=[];$row['applicable_targets']=[];$row['blocked_fields']=[];
   if($row['finding_type']==='auto_research_suggestions'&&in_array($row['review_status'],['new','follow_up'],true)&&(int)$row['activity_id']>0){
    $directorySchema??=bh_listing_directory_schema($db);$aid=(int)$row['activity_id'];
    if(!array_key_exists($aid,$activityRows))$activityRows[$aid]=bh_listing_research_row($db,'bh_activities',$aid);
    if($activityRows[$aid]){
     $preview=bh_listing_research_targets($db,$directorySchema,$activityRows[$aid],(array)($row['candidate']['suggested_fields']??[]));
     $row['applicable_fields']=array_keys($preview['targets']);$row['blocked_fields']=$preview['blocked'];
     foreach($preview['targets'] as $field=>$target)$row['applicable_targets'][$field]=array_intersect_key($target,array_flip(['table','column','record_id','label']));
    }
   }
   if($row['finding_type']==='auto_research_suggestions'&&in_array($row['review_status'],['new','follow_up'],true)&&isset($row['candidate']['suggested_fields']['timetable'])&&(int)$row['activity_id']>0){
    $directorySchema??=bh_listing_directory_schema($db);
    $aid=(int)$row['activity_id'];$relations=bh_listing_directory_relationships($directorySchema);
    if($relations['activity_schedules']||$relations['legacy_sessions']){
     $venueOptions[$aid]??=bh_listing_review_venues($db,$aid,$directorySchema);
     $row['timetable_venues']=$venueOptions[$aid];
    }
   }
   if($row['finding_type']==='source_content_change'&&in_array($row['review_status'],['new','follow_up'],true)&&(int)$row['activity_id']>0){
    $aid=(int)$row['activity_id'];if(!array_key_exists($aid,$activityRows))$activityRows[$aid]=bh_listing_research_row($db,'bh_activities',$aid);
    try{if(!$activityRows[$aid])throw new DomainException('Listing no longer exists.');bh_listing_content_approval_plan($activityRows[$aid],$row['candidate']);if(($row['candidate']['field']??null)==='price_from')bh_listing_content_price_guard($db,$aid);$row['content_can_apply']=true;}
    catch(InvalidArgumentException|DomainException $e){$row['content_can_apply']=false;$row['content_blocked_reason']=$e->getMessage();}
   }
   unset($row['candidate_json']);
  }unset($row);
  $counts=[];foreach($db->query("SELECT f.review_status,COUNT(*) AS total FROM bh_listing_check_findings f WHERE ".$kindWhere." GROUP BY f.review_status")->fetchAll(PDO::FETCH_ASSOC) as $r)$counts[$r['review_status']]=(int)$r['total'];
  $organisers=[];
  if(in_array('bh_organisers',$tables,true)){
   $orgCols=$db->query('SHOW COLUMNS FROM bh_organisers')->fetchAll(PDO::FETCH_COLUMN);
   if(in_array('id',$orgCols,true)&&in_array('organisation_name',$orgCols,true))$organisers=$db->query('SELECT id,organisation_name FROM bh_organisers ORDER BY organisation_name,id LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC);
  }
  bh_lcr_reply(200,['ok'=>true,'csrf'=>$_SESSION['bh_listing_review_csrf'],'items'=>$rows,'organisers'=>$organisers,'counts'=>$counts,'kind'=>$kind,'limit'=>$limit,'offset'=>$offset]);
 }
 if($method!=='POST')bh_lcr_reply(405,['ok'=>false,'error'=>'Method not allowed']);
  $origin=(string)($_SERVER['HTTP_ORIGIN']??'');$host=(string)($_SERVER['HTTP_HOST']??'');
  if($origin!==''&&(!filter_var($origin,FILTER_VALIDATE_URL)||strcasecmp((string)parse_url($origin,PHP_URL_HOST),preg_replace('/:\\d+$/','',$host))!==0)) bh_lcr_reply(403,['ok'=>false,'error'=>'Cross-origin request blocked']);
  if(in_array((string)($_SERVER['HTTP_SEC_FETCH_SITE']??''),['cross-site'],true)) bh_lcr_reply(403,['ok'=>false,'error'=>'Cross-site request blocked']);
  if((int)($_SERVER['CONTENT_LENGTH']??0)>65536) bh_lcr_reply(413,['ok'=>false,'error'=>'Request too large']);
 $input=json_decode((string)file_get_contents('php://input'),true);
 if(!is_array($input)||!hash_equals((string)$_SESSION['bh_listing_review_csrf'],(string)($input['csrf']??'')))bh_lcr_reply(403,['ok'=>false,'error'=>'Security check failed. Refresh and try again.']);
 $action=(string)($input['action']??'update_status');
 if($action==='add_research'){
  $activityId=(int)($input['activity_id']??0);
  $title=trim((string)($input['title']??''));
  $source=trim((string)($input['source_url']??''));
  $note=trim((string)($input['note']??''));
  if($activityId<1||$title===''||strlen($title)>250||$source===''||strlen($source)>1000||strlen($note)>1500)bh_lcr_reply(422,['ok'=>false,'error'=>'Enter a source title and valid source link.']);
  $parts=parse_url($source);
  if(!is_array($parts)||!in_array(strtolower((string)($parts['scheme']??'')),['http','https'],true)||empty($parts['host'])||isset($parts['user'])||isset($parts['pass'])||!filter_var($source,FILTER_VALIDATE_URL))bh_lcr_reply(422,['ok'=>false,'error'=>'The source link must be a valid http or https web address.']);
  $activity=$db->prepare('SELECT id,title FROM bh_activities WHERE id=? LIMIT 1');$activity->execute([$activityId]);$activityRow=$activity->fetch(PDO::FETCH_ASSOC);
  if(!$activityRow)bh_lcr_reply(404,['ok'=>false,'error'=>'The listing could not be found.']);
  $candidate=['title'=>$title,'website'=>$source,'snippet'=>$note,'provider'=>'Manual admin research','evidence_note'=>'Saved by an administrator as unverified source evidence. Verify the source and details before approving any listing changes.'];
  $insert=$db->prepare("INSERT INTO bh_listing_check_findings(check_type,activity_id,term_id,candidate_json,finding_type,confidence,source_url,checked_at,review_status) VALUES('discovery',?,NULL,?,'manual_research_source',NULL,?,NOW(),'new')");
  $insert->execute([$activityId,json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE),$source]);
  bh_lcr_reply(200,['ok'=>true,'message'=>'Source saved to the Listing Review Queue. It has not changed the listing.','finding_id'=>(int)$db->lastInsertId()]);
 }
 if(in_array($action,['archive_discovery','restore_discovery'],true)){
  $id=(int)($input['id']??0);$identity=$input['identity']??null;$restore=$action==='restore_discovery';
  if($id<1||(!$restore&&$identity!==null&&!is_array($identity)))bh_lcr_reply(422,['ok'=>false,'error'=>'Invalid discovery archive decision.']);
  if(!bh_discovery_identity_lock($db))bh_lcr_reply(409,['ok'=>false,'error'=>'Discovery is saving a result. Please try again.']);
  $failure=null;$code=422;
  try{
   $db->beginTransaction();bh_listing_require_transactional($db,['bh_listing_check_findings']);
   bh_discovery_review_archive($db,$id,$restore,$restore?null:$identity);
   $db->commit();
  }catch(InvalidArgumentException $e){if($db->inTransaction())$db->rollBack();$failure=$e->getMessage();}
   catch(DomainException $e){if($db->inTransaction())$db->rollBack();$failure=$e->getMessage();$code=409;}
   catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
   finally{bh_discovery_identity_unlock($db);}
  if($failure!==null)bh_lcr_reply($code,['ok'=>false,'error'=>$failure]);
  bh_lcr_reply(200,['ok'=>true,'message'=>$restore?'Discovery manually restored to Needs review.':'Discovery archived. Matching URLs and specific activity/location identities will be excluded from future discovery.']);
 }
 if(in_array($action,['save_discovery_draft','approve_discovery_draft'],true)){
  $id=(int)($input['id']??0);$draft=$input['draft']??null;
  if($id<1||!is_array($draft))bh_lcr_reply(422,['ok'=>false,'error'=>'Draft details are required.']);
  if(!bh_discovery_identity_lock($db))bh_lcr_reply(409,['ok'=>false,'error'=>'Discovery is saving a result. Please try again.']);
  $response=null;$responseCode=200;
  try{
   $db->beginTransaction();
   $q=$db->prepare("SELECT candidate_json,review_status,activity_id FROM bh_listing_check_findings WHERE id=? AND check_type='discovery' AND finding_type='discovery_candidate' FOR UPDATE");$q->execute([$id]);$finding=$q->fetch(PDO::FETCH_ASSOC);
   if(!$finding||!in_array($finding['review_status'],['new','follow_up'],true)||$finding['activity_id'])throw new DomainException('This discovery draft is no longer awaiting review.');
   bh_listing_require_review_version($finding,$input['review_version']??null);
   $candidate=json_decode((string)$finding['candidate_json'],true,512,JSON_THROW_ON_ERROR);
   bh_listing_require_transactional($db,['bh_listing_check_findings']);
   $candidate['draft']=bh_listing_discovery_draft_input($draft);
   $activityId=null;$status='follow_up';$created=null;
   if($action==='approve_discovery_draft'){
    $created=bh_listing_create_discovery_draft($db,$id,$candidate['draft']);
    $activityId=$created['activity_id'];$status='approved';
    $candidate['created_activity_id']=$activityId;
    $candidate['directory_draft']=$created;
   }
   $q=$db->prepare('UPDATE bh_listing_check_findings SET candidate_json=?,activity_id=?,review_status=?,reviewed_at=NOW() WHERE id=?');
   $q->execute([json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),$activityId,$status,$id]);
   $db->commit();
   $response=['ok'=>true,'message'=>$activityId?'Directory draft created (not published).'.(!empty($created['retained_draft_fields'])?' Unsupported fields retained in the review record: '.implode(', ',$created['retained_draft_fields']).'.':''):'Discovery draft edits saved.'];
  }catch(InvalidArgumentException $e){if($db->inTransaction())$db->rollBack();$responseCode=422;$response=['ok'=>false,'error'=>$e->getMessage()];}
   catch(DomainException $e){if($db->inTransaction())$db->rollBack();$responseCode=409;$response=['ok'=>false,'error'=>$e->getMessage()];}
   catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
   finally{bh_discovery_identity_unlock($db);}
  bh_lcr_reply($responseCode,$response);
 }
 if($action==='apply_timetable'){
  $id=(int)($input['id']??0);$sessionInput=$input['sessions']??null;
  if($id<1||!is_array($sessionInput))bh_lcr_reply(422,['ok'=>false,'error'=>'Confirmed session details are required.']);
  $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$db->beginTransaction();
  try{
   $q=$db->prepare("SELECT activity_id,candidate_json,review_status FROM bh_listing_check_findings WHERE id=? AND check_type='research' AND finding_type='auto_research_suggestions' FOR UPDATE");
   $q->execute([$id]);$finding=$q->fetch(PDO::FETCH_ASSOC);
   if(!$finding||!in_array($finding['review_status'],['new','follow_up'],true))throw new DomainException('This finding is no longer pending review.');
   bh_listing_require_review_version($finding,$input['review_version']??null);
   $candidate=json_decode((string)$finding['candidate_json'],true,512,JSON_THROW_ON_ERROR);
   if(!is_array($candidate['suggested_fields']['timetable']??null))throw new DomainException('No pending timetable evidence is available.');
   $aid=(int)$finding['activity_id'];
   $q=$db->prepare('SELECT * FROM bh_activities WHERE id=? FOR UPDATE');$q->execute([$aid]);
   $activity=$q->fetch(PDO::FETCH_ASSOC);if(!$activity||in_array(strtolower((string)($activity['status']??'')),['archived','closed','trash','deleted'],true))throw new DomainException('Listing no longer exists or is archived.');
   $saved=bh_listing_append_reviewed_sessions($db,$aid,$sessionInput);
   $days=[1=>'Monday',2=>'Tuesday',3=>'Wednesday',4=>'Thursday',5=>'Friday',6=>'Saturday',7=>'Sunday'];
   $summary=[];foreach($saved as $entry){$session=$entry['session'];$summary[]=$days[$session['day_of_week']].' '.$session['start_time'].'–'.$session['end_time'].' (weekly, venue #'.$session['venue_id'].')';}
   $candidate['applied_fields']['timetable']=['old_value'=>null,'value'=>implode('; ',$summary),'suggestion'=>$candidate['suggested_fields']['timetable'],'saved_sessions'=>$saved,'applied_at'=>gmdate('c'),'reviewer'=>(string)($_SESSION['bh_admin_username']??'Administrator')];
   unset($candidate['suggested_fields']['timetable']);
   $status=empty($candidate['suggested_fields'])?'approved':'follow_up';
   $q=$db->prepare('UPDATE bh_listing_check_findings SET candidate_json=?,review_status=?,reviewed_at=NOW() WHERE id=?');
   $q->execute([json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),$status,$id]);
   $db->commit();
   bh_lcr_reply(200,['ok'=>true,'message'=>count($saved).' confirmed weekly session(s) saved to the existing directory timetable. Other suggestions remain for review.']);
  }catch(InvalidArgumentException $e){$db->rollBack();bh_lcr_reply(422,['ok'=>false,'error'=>$e->getMessage()]);}
   catch(DomainException $e){$db->rollBack();bh_lcr_reply(409,['ok'=>false,'error'=>$e->getMessage()]);}
   catch(Throwable $e){$db->rollBack();throw $e;}
 }
 if($action==='apply_content_change'){
  try{$updated=bh_listing_content_approve($db,(int)($input['id']??0),($input['confirmed']??false)===true,(string)($_SESSION['bh_admin_username']??'Administrator'),$input['review_version']??null);bh_lcr_reply(200,['ok'=>true,'message'=>'Selected existing listing field updated. Other fields were not changed.']);}
  catch(InvalidArgumentException $e){bh_lcr_reply(422,['ok'=>false,'error'=>$e->getMessage()]);}
  catch(DomainException $e){bh_lcr_reply(409,['ok'=>false,'error'=>$e->getMessage()]);}
 }
 if($action==='apply_suggestions'){
  $id=(int)($input['id']??0);$selected=$input['fields']??null;
  if($id<1||!is_array($selected)||!array_is_list($selected)||!is_array($input['expected_targets']??null))bh_lcr_reply(422,['ok'=>false,'error'=>'Select suggestions to apply. Refresh to see the current destinations.']);
  // InnoDB next-key locks protect exclusive relationship checks against new references.
  $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
  $db->beginTransaction();
  try{
   $q=$db->prepare("SELECT activity_id,candidate_json,review_status FROM bh_listing_check_findings WHERE id=? AND check_type='research' AND finding_type='auto_research_suggestions' FOR UPDATE");$q->execute([$id]);$finding=$q->fetch(PDO::FETCH_ASSOC);
   if(!$finding||!in_array($finding['review_status'],['new','follow_up'],true))throw new DomainException('This finding is no longer pending review.');
   bh_listing_require_review_version($finding,$input['review_version']??null);
   $candidate=json_decode((string)$finding['candidate_json'],true,512,JSON_THROW_ON_ERROR);
   $q=$db->prepare('SELECT * FROM bh_activities WHERE id=? FOR UPDATE');$q->execute([(int)$finding['activity_id']]);$activity=$q->fetch(PDO::FETCH_ASSOC);
   if(!$activity||in_array(strtolower((string)($activity['status']??'')),['archived','closed','trash','deleted'],true))throw new DomainException('Listing no longer exists or is archived.');
   bh_listing_require_transactional($db,['bh_listing_check_findings','bh_activities']);
   $schema=bh_listing_directory_schema($db);
   $updates=bh_listing_research_target_plan($db,$schema,$activity,(array)($candidate['suggested_fields']??[]),$selected,(array)($input['expected_targets']??[]));
   if(isset($updates['price_from'])){
    $projections=bh_listing_schedule_projection(bh_listing_schema_columns($schema,'bh_activity_schedules'),bh_listing_schema_columns($schema,'bh_sessions'),bh_listing_schema_columns($schema,'bh_venues'));
    $priceSelect=array_values(array_filter($projections,static fn($sql)=>str_ends_with($sql,' AS priced_session_count')));
    if($priceSelect){
     $q=$db->prepare('SELECT '.implode(',',$priceSelect).' FROM bh_activities a WHERE a.id=?');
     $q->execute([(int)$finding['activity_id']]);
     if((int)$q->fetchColumn()>0)throw new DomainException('A current session already has a price. Review the existing timetable pricing before applying this suggestion.');
    }
   }
   bh_listing_apply_research_targets($db,$updates);
   foreach($updates as $field=>$target){
    $candidate['applied_fields'][$field]=['old_value'=>$target['old_value'],'value'=>$target['value'],'target_table'=>$target['table'],'target_column'=>$target['column'],'target_id'=>$target['record_id'],'target_label'=>$target['label'],'suggestion'=>$candidate['suggested_fields'][$field],'applied_at'=>gmdate('c')];
    unset($candidate['suggested_fields'][$field]);
   }
   $status=empty($candidate['suggested_fields'])?'approved':'follow_up';
   $save=$db->prepare('UPDATE bh_listing_check_findings SET candidate_json=?,review_status=?,reviewed_at=NOW() WHERE id=?');
   $save->execute([json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),$status,$id]);
   $db->commit();
   bh_lcr_reply(200,['ok'=>true,'message'=>count($updates).' selected field(s) applied. Unselected suggestions remain for review.']);
  }catch(InvalidArgumentException $e){$db->rollBack();bh_lcr_reply(422,['ok'=>false,'error'=>$e->getMessage()]);}
   catch(DomainException $e){$db->rollBack();bh_lcr_reply(409,['ok'=>false,'error'=>$e->getMessage()]);}
   catch(Throwable $e){$db->rollBack();throw $e;}
 }
 if($action!=='update_status')bh_lcr_reply(422,['ok'=>false,'error'=>'Unknown review action.']);
 $id=(int)($input['id']??0);$status=(string)($input['review_status']??'');
 if($id<1||!in_array($status,['new','correct','incorrect','follow_up','approved','rejected','resolved'],true))bh_lcr_reply(422,['ok'=>false,'error'=>'Invalid review update.']);
 $check=$db->prepare("SELECT finding_type,review_status FROM bh_listing_check_findings WHERE id=?");$check->execute([$id]);
 $existing=$check->fetch(PDO::FETCH_ASSOC);$type=$existing['finding_type']??null;
 if($type==='source_content_observation')bh_lcr_reply(422,['ok'=>false,'error'=>'Internal source observation is read-only.']);
 if($type==='source_content_change'&&(!in_array($existing['review_status'],['new','follow_up'],true)||$status==='approved'))bh_lcr_reply(422,['ok'=>false,'error'=>'Use the explicit replacement control for pending changes. Completed change history cannot be reopened.']);
 if($type==='discovery_candidate')bh_lcr_reply(422,['ok'=>false,'error'=>'Use the discovery draft, Archive or Restore controls.']);
 if($status==='approved'){
  if($type==='auto_research_suggestions')bh_lcr_reply(422,['ok'=>false,'error'=>'Use Apply selected fields to approve research changes.']);
 }
 $stmt=$db->prepare("UPDATE bh_listing_check_findings SET review_status=?,reviewed_at=NOW() WHERE id=? AND finding_type NOT IN('discovery_candidate','source_content_observation') AND (finding_type<>'source_content_change' OR review_status IN('new','follow_up'))");$stmt->execute([$status,$id]);
 if(!$stmt->rowCount()){if($type==='source_content_change')bh_lcr_reply(409,['ok'=>false,'error'=>'This change no longer awaits review. Refresh the queue.']);$check=$db->prepare('SELECT finding_type,activity_id FROM bh_listing_check_findings WHERE id=?');$check->execute([$id]);$existing=$check->fetch(PDO::FETCH_ASSOC);if(!$existing)bh_lcr_reply(404,['ok'=>false,'error'=>'Finding not found.']);if($existing['finding_type']==='discovery_candidate'&&$existing['activity_id'])bh_lcr_reply(409,['ok'=>false,'error'=>'This discovery already created a directory draft. Manage the listing in Activity Manager.']);}
 bh_lcr_reply(200,['ok'=>true,'message'=>'Review status saved.']);
} catch(Throwable $e){error_log('Listing review queue: '.$e->getMessage());bh_lcr_reply(500,['ok'=>false,'error'=>'Unable to load or update the review queue.']);}
