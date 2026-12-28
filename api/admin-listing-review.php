<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
ini_set('session.use_strict_mode','1');
ini_set('session.use_only_cookies','1');
$secure=!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off';
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>$secure,'httponly'=>true,'samesite'=>'Lax']);
session_name('BUBBAHUB_ADMINSESSID');
session_start();
function bh_lcr_reply(int $status,array $data): never { http_response_code($status); echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE); exit; }
if(empty($_SESSION['bh_admin_authenticated'])) bh_lcr_reply(401,['ok'=>false,'error'=>'Admin login required.']);
try {
 require_once __DIR__.'/db.php'; require_once __DIR__.'/lib/listing-research-approval.php'; $db=bh_mysql();
 foreach(['bh_listing_check_findings','bh_activities'] as $table){$q=$db->query('SHOW TABLES LIKE '.$db->quote($table));if(!$q->fetchColumn())bh_lcr_reply(503,['ok'=>false,'error'=>'Listing Checker database migration is required.']);}
 $_SESSION['bh_listing_review_csrf']??=bin2hex(random_bytes(32));
 $method=$_SERVER['REQUEST_METHOD']??'GET';
 if($method==='GET'){
  $status=(string)($_GET['status']??'new');$allowed=['all','new','follow_up','approved','rejected','correct','incorrect','resolved'];
  if(!in_array($status,$allowed,true))$status='new';
  $limit=max(1,min(100,(int)($_GET['limit']??50)));$offset=max(0,min(100000,(int)($_GET['offset']??0)));
  $where=$status==='all'?'':' WHERE f.review_status=?';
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
  foreach($rows as &$row){$row['candidate']=json_decode((string)$row['candidate_json'],true)?:[];$row['applicable_fields']=array_values(array_intersect(array_keys(bh_listing_approval_fields()),$cols));unset($row['candidate_json']);}unset($row);
  $counts=[];foreach($db->query('SELECT review_status,COUNT(*) AS total FROM bh_listing_check_findings GROUP BY review_status')->fetchAll(PDO::FETCH_ASSOC) as $r)$counts[$r['review_status']]=(int)$r['total'];
  $organisers=[];
  if(in_array('bh_organisers',$tables,true)){
   $orgCols=$db->query('SHOW COLUMNS FROM bh_organisers')->fetchAll(PDO::FETCH_COLUMN);
   if(in_array('id',$orgCols,true)&&in_array('organisation_name',$orgCols,true))$organisers=$db->query('SELECT id,organisation_name FROM bh_organisers ORDER BY organisation_name,id LIMIT 1000')->fetchAll(PDO::FETCH_ASSOC);
  }
  bh_lcr_reply(200,['ok'=>true,'csrf'=>$_SESSION['bh_listing_review_csrf'],'items'=>$rows,'organisers'=>$organisers,'counts'=>$counts,'limit'=>$limit,'offset'=>$offset]);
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
 if(in_array($action,['save_discovery_draft','approve_discovery_draft'],true)){
  $id=(int)($input['id']??0);$draft=$input['draft']??null;
  if($id<1||!is_array($draft))bh_lcr_reply(422,['ok'=>false,'error'=>'Draft details are required.']);
  $db->beginTransaction();
  try{
   $q=$db->prepare("SELECT candidate_json,review_status,activity_id FROM bh_listing_check_findings WHERE id=? AND check_type='discovery' AND finding_type='discovery_candidate' FOR UPDATE");$q->execute([$id]);$finding=$q->fetch(PDO::FETCH_ASSOC);
   if(!$finding||!in_array($finding['review_status'],['new','follow_up'],true)||$finding['activity_id'])throw new DomainException('This discovery draft is no longer awaiting review.');
   $candidate=json_decode((string)$finding['candidate_json'],true,512,JSON_THROW_ON_ERROR);
   $title=trim((string)($draft['title']??''));$description=trim((string)($draft['description']??''));$website=trim((string)($draft['website']??''));$booking=trim((string)($draft['booking_url']??''));$price=trim((string)($draft['price_from']??''));$organiser=(int)($draft['organiser_id']??0);
   if($title===''||strlen($title)>190||strlen($description)>6000)throw new InvalidArgumentException('Enter a title (up to 190 characters) and description (up to 6000 characters).');
   if($website!=='')$website=bh_listing_approval_value('website',$website);
   if($booking!=='')$booking=bh_listing_approval_value('booking_url',$booking);
   if($price!=='')$price=bh_listing_approval_value('price_from',$price);
   $candidate['draft']=['title'=>$title,'description'=>$description,'website'=>$website,'booking_url'=>$booking,'price_from'=>$price,'organiser_id'=>$organiser];
   $activityId=null;$status='follow_up';
   if($action==='approve_discovery_draft'){
    if($organiser<1)throw new InvalidArgumentException('Choose an existing organiser before creating the directory draft.');
    $columns=$db->query('SHOW COLUMNS FROM bh_activities')->fetchAll(PDO::FETCH_COLUMN);
    $required=['organiser_id','title','slug','status'];
    if(array_diff($required,$columns))throw new DomainException('Current activity schema does not support safe draft creation.');
    $q=$db->prepare('SELECT id FROM bh_organisers WHERE id=? FOR UPDATE');$q->execute([$organiser]);if(!$q->fetchColumn())throw new DomainException('Selected organiser no longer exists.');
    $q=$db->prepare('SELECT id FROM bh_activities WHERE organiser_id=? AND LOWER(TRIM(title))=LOWER(TRIM(?)) LIMIT 1');$q->execute([$organiser,$title]);if($q->fetchColumn())throw new DomainException('An activity with this title already exists for the selected organiser.');
    $values=['organiser_id'=>$organiser,'title'=>$title,'slug'=>'discovery-'.$id.'-'.substr(bin2hex(random_bytes(6)),0,12),'status'=>'draft'];
    foreach(['description'=>$description,'website'=>$website,'booking_url'=>$booking,'price_from'=>$price] as $field=>$value){
     if($value!==''&&in_array($field,$columns,true))$values[$field]=$value;
    }
    // The original website/source stays in the finding if the activity schema has no website field.
    $create=$db->prepare('INSERT INTO bh_activities ('.implode(',',array_keys($values)).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')');
    $create->execute(array_values($values));$activityId=(int)$db->lastInsertId();
    $candidate['created_activity_id']=$activityId;$status='approved';
   }
   $q=$db->prepare('UPDATE bh_listing_check_findings SET candidate_json=?,activity_id=?,review_status=?,reviewed_at=NOW() WHERE id=?');
   $q->execute([json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),$activityId,$status,$id]);
   $db->commit();
   bh_lcr_reply(200,['ok'=>true,'message'=>$activityId?'Directory draft created (not published).':'Discovery draft edits saved.']);
  }catch(InvalidArgumentException $e){$db->rollBack();bh_lcr_reply(422,['ok'=>false,'error'=>$e->getMessage()]);}
   catch(DomainException $e){$db->rollBack();bh_lcr_reply(409,['ok'=>false,'error'=>$e->getMessage()]);}
   catch(Throwable $e){$db->rollBack();throw $e;}
 }
 if($action==='apply_suggestions'){
  $id=(int)($input['id']??0);$selected=$input['fields']??null;
  if($id<1||!is_array($selected)||!array_is_list($selected))bh_lcr_reply(422,['ok'=>false,'error'=>'Select suggestions to apply.']);
  $db->beginTransaction();
  try{
   $q=$db->prepare("SELECT activity_id,candidate_json,review_status FROM bh_listing_check_findings WHERE id=? AND check_type='research' AND finding_type='auto_research_suggestions' FOR UPDATE");$q->execute([$id]);$finding=$q->fetch(PDO::FETCH_ASSOC);
   if(!$finding||!in_array($finding['review_status'],['new','follow_up'],true))throw new DomainException('This finding is no longer pending review.');
   $candidate=json_decode((string)$finding['candidate_json'],true,512,JSON_THROW_ON_ERROR);
   $q=$db->prepare('SELECT * FROM bh_activities WHERE id=? FOR UPDATE');$q->execute([(int)$finding['activity_id']]);$activity=$q->fetch(PDO::FETCH_ASSOC);
   if(!$activity)throw new DomainException('Listing no longer exists.');
   $updates=bh_listing_approval_plan($activity,(array)($candidate['suggested_fields']??[]),$selected);
   $assignments=[];foreach(array_keys($updates) as $field)$assignments[]='`'.$field.'`=?';
   // Identifiers come exclusively from the allowlist; values come from the locked stored finding.
   $apply=$db->prepare('UPDATE bh_activities SET '.implode(',',$assignments).' WHERE id=?');
   $apply->execute([...array_values($updates),(int)$finding['activity_id']]);
   foreach($updates as $field=>$value){
    $candidate['applied_fields'][$field]=['old_value'=>$activity[$field]??null,'value'=>$value,'suggestion'=>$candidate['suggested_fields'][$field],'applied_at'=>gmdate('c')];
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
 if($status==='approved'){
  $check=$db->prepare("SELECT finding_type FROM bh_listing_check_findings WHERE id=?");$check->execute([$id]);
  $type=$check->fetchColumn();
  if($type==='auto_research_suggestions')bh_lcr_reply(422,['ok'=>false,'error'=>'Use Apply selected fields to approve research changes.']);
  if($type==='discovery_candidate')bh_lcr_reply(422,['ok'=>false,'error'=>'Use Create directory draft to approve discovery.']);
 }
 $stmt=$db->prepare("UPDATE bh_listing_check_findings SET review_status=?,reviewed_at=NOW() WHERE id=? AND NOT (finding_type='discovery_candidate' AND activity_id IS NOT NULL)");$stmt->execute([$status,$id]);
 if(!$stmt->rowCount()){$check=$db->prepare('SELECT finding_type,activity_id FROM bh_listing_check_findings WHERE id=?');$check->execute([$id]);$existing=$check->fetch(PDO::FETCH_ASSOC);if(!$existing)bh_lcr_reply(404,['ok'=>false,'error'=>'Finding not found.']);if($existing['finding_type']==='discovery_candidate'&&$existing['activity_id'])bh_lcr_reply(409,['ok'=>false,'error'=>'This discovery already created a directory draft. Manage the listing in Activity Manager.']);}
 bh_lcr_reply(200,['ok'=>true,'message'=>'Review status saved.']);
} catch(Throwable $e){error_log('Listing review queue: '.$e->getMessage());bh_lcr_reply(500,['ok'=>false,'error'=>'Unable to load or update the review queue.']);}
