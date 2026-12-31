<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/listing-research-targets.php';
require_once __DIR__.'/../api/lib/listing-discovery-identity.php';
function check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function rejects(callable $f,string $message):void {try{$f();}catch(InvalidArgumentException|DomainException $e){return;}throw new RuntimeException($message);}
$baseSession=['venue_id'=>'1','day_of_week'=>'2','start_time'=>'10:00','end_time'=>'11:15','weekly_confirmed'=>true];
$validated=bh_listing_reviewed_session_input($baseSession);
check($validated['duration_minutes']===75&&$validated['frequency']==='weekly','Weekly confirmed sessions use actual times');
rejects(fn()=>bh_listing_reviewed_session_input(array_replace($baseSession,['weekly_confirmed'=>false])),'One-off or unconfirmed event cannot be made weekly');
rejects(fn()=>bh_listing_reviewed_session_input(array_replace($baseSession,['end_time'=>'09:00'])),'End must be after start');
rejects(fn()=>bh_listing_reviewed_session_input(array_replace($baseSession,['start_date'=>'2027-02-30'])),'Invalid date rejected');
rejects(fn()=>bh_listing_discovery_draft_input(['title'=>'Group','organiser_id'=>'1','organiser_name'=>'New']),'Existing and new organiser cannot be selected together');

if(getenv('LISTING_CHECKER_TEST_MYSQL')==='1'){
    // Only the separate disposable CI fixture database on loopback. No
    // application database credentials or configuration are loaded.
    $db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_checker_write_test;charset=utf8mb4','root',(string)getenv('MYSQL_PWD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE bh_organisers (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,organisation_name VARCHAR(190) NOT NULL,slug VARCHAR(190) UNIQUE NOT NULL,website VARCHAR(255) NULL,email VARCHAR(254) NULL,phone VARCHAR(50) NULL,status ENUM('draft','pending','published','suspended') NOT NULL DEFAULT 'draft') ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_activities (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,organiser_id BIGINT UNSIGNED NOT NULL,title VARCHAR(190) NOT NULL,slug VARCHAR(190) UNIQUE NOT NULL,description TEXT NULL,category VARCHAR(120) NULL,age_range VARCHAR(255) NULL,price_from DECIMAL(10,2) NULL,booking_url VARCHAR(500) NULL,contact_phone VARCHAR(50) NULL,status ENUM('draft','pending','published','archived') NOT NULL DEFAULT 'draft') ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_venues (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,activity_id BIGINT UNSIGNED NOT NULL,venue_name VARCHAR(190) NOT NULL,address TEXT NULL,town VARCHAR(120) NULL,region VARCHAR(120) NULL,postcode VARCHAR(20) NULL) ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_activity_venues (activity_id BIGINT UNSIGNED NOT NULL,venue_id BIGINT UNSIGNED NOT NULL,is_primary TINYINT NOT NULL DEFAULT 0,PRIMARY KEY(activity_id,venue_id)) ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_sessions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,venue_id BIGINT UNSIGNED NOT NULL,day_of_week TINYINT NOT NULL,start_time TIME NOT NULL,end_time TIME NULL,duration_minutes SMALLINT NULL,frequency VARCHAR(80) NULL DEFAULT 'weekly',term_time_only TINYINT NOT NULL DEFAULT 0,start_date DATE NULL,end_date DATE NULL) ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_activity_schedules (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,activity_id BIGINT UNSIGNED NOT NULL,venue_id BIGINT UNSIGNED NOT NULL,day_of_week TINYINT NOT NULL,start_time TIME NOT NULL,end_time TIME NULL,term_time_only TINYINT NOT NULL DEFAULT 0,active TINYINT NOT NULL DEFAULT 1,start_date DATE NULL,end_date DATE NULL) ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_listing_check_findings (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,check_type VARCHAR(30),finding_type VARCHAR(80),activity_id BIGINT UNSIGNED NULL,source_url VARCHAR(1000),candidate_json MEDIUMTEXT,review_status VARCHAR(30),reviewed_at DATETIME NULL) ENGINE=InnoDB");
    $db->exec("INSERT INTO bh_organisers (organisation_name,slug,status,website) VALUES ('Existing organiser','existing','published','https://example.org/original')");
    $db->exec("INSERT INTO bh_activities (organiser_id,title,slug,status) VALUES (1,'Existing class','existing-class','published'),(1,'Other class','other-class','published')");
    $db->exec("INSERT INTO bh_venues (activity_id,venue_name,town) VALUES (1,'First hall','Exeter'),(2,'Other hall','Exeter')");

    // Actual eWebAll venue shape also requires a separate modern name.
    $db->exec("ALTER TABLE bh_venues ADD COLUMN name VARCHAR(255) NOT NULL DEFAULT 'fixture', ADD COLUMN status ENUM('draft','published','archived') NOT NULL DEFAULT 'published'");
    $db->exec("ALTER TABLE bh_venues ALTER COLUMN name DROP DEFAULT");

    $draft=bh_listing_discovery_draft_input(['title'=>'New craft group','organiser_id'=>'1','website'=>'https://example.org/craft','venue_name'=>'Craft hall','venue_town'=>'Exeter','venue_address'=>'10 High Street']);
    $db->beginTransaction();$created=bh_listing_create_discovery_draft($db,123,$draft);$db->commit();
    $aid=$created['activity_id'];$vid=$created['venue_id'];
    check($created['organiser_id']===1&&!$created['created_organiser']&&$vid>0,'Existing organiser associated and new owned venue created');
    check($created['retained_draft_fields']===['website'],'Unsupported activity website preserved for review');
    check($db->query('SELECT status FROM bh_activities WHERE id='.(int)$aid)->fetchColumn()==='draft','Discovery never publishes');
    check((int)$db->query('SELECT activity_id FROM bh_venues WHERE id='.(int)$vid)->fetchColumn()===$aid,'Venue belongs to newly created activity');
    check($db->query('SELECT name FROM bh_venues WHERE id='.(int)$vid)->fetchColumn()==='Craft hall','Required eWebAll name mirrors venue_name');
    $visibility=bh_listing_public_venue_predicate(bh_listing_directory_schema($db));
    check((int)$db->query('SELECT COUNT(*) FROM bh_venues v WHERE v.id='.(int)$vid.$visibility)->fetchColumn()===0,'Draft-owned venue excluded from public index');
    $db->exec("UPDATE bh_activities SET status='published' WHERE id=".(int)$aid);
    check((int)$db->query('SELECT COUNT(*) FROM bh_venues v WHERE v.id='.(int)$vid.$visibility)->fetchColumn()===1,'Published activity makes its venue visible');
    $db->exec("UPDATE bh_activities SET status='draft' WHERE id=".(int)$aid);
    $db->prepare('INSERT INTO bh_activity_venues(activity_id,venue_id) VALUES (2,?)')->execute([$vid]);
    check((int)$db->query('SELECT COUNT(*) FROM bh_venues v WHERE v.id='.(int)$vid.$visibility)->fetchColumn()===1,'Published shared link keeps venue visible even when original owner is draft');
    $db->prepare('DELETE FROM bh_activity_venues WHERE activity_id=2 AND venue_id=?')->execute([$vid]);
    check($db->query('SELECT website FROM bh_organisers WHERE id=1')->fetchColumn()==='https://example.org/original','Existing organiser unchanged');

    $new=bh_listing_discovery_draft_input(['title'=>'New toddler group','organiser_name'=>'New organiser','organiser_website'=>'https://example.org/new']);
    $db->beginTransaction();$createdNew=bh_listing_create_discovery_draft($db,124,$new);$db->commit();
    check($createdNew['created_organiser']===true&&$db->query('SELECT status FROM bh_organisers WHERE id='.(int)$createdNew['organiser_id'])->fetchColumn()==='draft','New organiser remains private');
    $db->beginTransaction();rejects(fn()=>bh_listing_create_discovery_draft($db,125,$new),'Existing organisation must be selected, not duplicated');$db->rollBack();
    check((int)$db->query('SELECT COUNT(*) FROM bh_organisers')->fetchColumn()===2,'Rejected duplicate did not add organiser');
    $db->beginTransaction();rejects(fn()=>bh_listing_create_discovery_draft($db,126,$draft),'Duplicate activity rejected');$db->rollBack();

    $run=static function(int $activityId,array $input)use($db):array{
        $db->beginTransaction();
        try{$q=$db->prepare('SELECT id FROM bh_activities WHERE id=? FOR UPDATE');$q->execute([$activityId]);$q->fetchColumn();
            $result=bh_listing_append_reviewed_session($db,$activityId,bh_listing_reviewed_session_input($input));$db->commit();return $result;
        }catch(Throwable $e){$db->rollBack();throw $e;}
    };
    rejects(fn()=>$run($aid,array_replace($baseSession,['venue_id'=>'2'])),'Venue for another activity cannot be used');
    $saved=$run($aid,array_replace($baseSession,['venue_id'=>(string)$vid]));
    check($saved['table']==='bh_sessions'&&$saved['session_id']>0,'Direct venue without modern timetable uses existing editor-compatible legacy sessions');
    check((int)$db->query('SELECT COUNT(*) FROM bh_sessions')->fetchColumn()===1,'Exactly one session added');
    rejects(fn()=>$run($aid,array_replace($baseSession,['venue_id'=>(string)$vid])),'Do not duplicate or replace a timetable that is now current');

    $db->exec("INSERT INTO bh_activity_schedules (activity_id,venue_id,day_of_week,start_time,end_time,active,end_date) VALUES (1,1,1,'09:00','10:00',1,DATE_SUB(CURDATE(),INTERVAL 1 DAY))");
    $modern=$run(1,$baseSession);
    check($modern['table']==='bh_activity_schedules','Expired modern timetable gets a new activity-owned modern session');
    check((int)$db->query('SELECT COUNT(*) FROM bh_activity_schedules WHERE activity_id=1')->fetchColumn()===2,'Old schedule preserved');
    check((int)$db->query('SELECT COUNT(*) FROM bh_sessions')->fetchColumn()===1,'No invisible legacy row written when modern rows exist');
    // Exercise existing related rows, including stale consent and both ownership layouts.
    $schema=bh_listing_directory_schema($db);
    $contact=['contact_email'=>['value'=>'classes@example.org'],'contact_phone'=>['value'=>'023 8000 1234'],'website'=>['value'=>'https://example.org/other']];
    $newAid=(int)$createdNew['activity_id'];$newOrg=(int)$createdNew['organiser_id'];
    $preview=static fn(int $id,array $suggestions):array=>bh_listing_research_targets($db,$schema,bh_listing_research_row($db,'bh_activities',$id),$suggestions);
    $p=$preview(1,$contact);
    check(!isset($p['targets']['contact_email'],$p['targets']['website'])&&isset($p['blocked']['contact_email'],$p['blocked']['website']),'Shared or populated organiser details are not writable');
    check($p['targets']['contact_phone']['table']==='bh_activities','Activity-local contact remains independently writable');
    $p=$preview($newAid,$contact);
    check($p['targets']['contact_email']['table']==='bh_organisers'&&$p['targets']['contact_email']['record_id']===$newOrg,'Exclusive organiser email fallback uses existing organiser');
    $apply=static function(int $id,array $suggestions,array $fields,array $expected)use($db):array{
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$db->beginTransaction();
        try{$a=bh_listing_research_row($db,'bh_activities',$id,true);$plan=bh_listing_research_target_plan($db,bh_listing_directory_schema($db),$a,$suggestions,$fields,$expected);bh_listing_apply_research_targets($db,$plan);$db->commit();return $plan;}
        catch(Throwable $e){$db->rollBack();throw $e;}
    };
    $wrong=$p['targets'];$wrong['contact_email']['record_id']=1;
    rejects(fn()=>$apply($newAid,$contact,['contact_email'],$wrong),'Changed destination cannot be approved silently');
    $db->exec("INSERT INTO bh_activities (organiser_id,title,slug) VALUES (".$newOrg.",'Shared temporarily','shared-temporarily')");
    rejects(fn()=>$apply($newAid,$contact,['contact_email'],$p['targets']),'Organiser becoming shared after preview blocks approval');
    $db->exec("DELETE FROM bh_activities WHERE slug='shared-temporarily'");
    $apply($newAid,$contact,['contact_email'],$p['targets']);
    check($db->query('SELECT email FROM bh_organisers WHERE id='.$newOrg)->fetchColumn()==='classes@example.org','Approved email saved on existing organiser');
    check($db->query('SELECT email FROM bh_organisers WHERE id=1')->fetchColumn()===null,'Shared organiser untouched');
    check($db->query('SELECT contact_phone FROM bh_activities WHERE id='.$newAid)->fetchColumn()===null,'Unticked phone not saved');
    rejects(fn()=>$apply($newAid,$contact,['contact_email'],$p['targets']),'Never overwrite saved organiser email');
    $p=$preview(1,$contact);$apply(1,$contact,['contact_phone'],$p['targets']);
    check($db->query('SELECT contact_phone FROM bh_activities WHERE id=1')->fetchColumn()==='023 8000 1234','Direct activity phone saved');
    $location=['town'=>['value'=>'Plymouth'],'postcode'=>['value'=>'EX1 1AA']];
    $p=$preview($aid,$location);
    check(isset($p['blocked']['town'])&&$p['targets']['postcode']['record_id']===$vid,'Existing town preserved; sole venue postcode eligible');
    $db->exec('INSERT INTO bh_activity_venues (activity_id,venue_id) VALUES (2,'.(int)$vid.')');
    rejects(fn()=>$apply($aid,$location,['postcode'],$p['targets']),'Another activity junction reference blocks venue edit');
    $db->exec('DELETE FROM bh_activity_venues');
    $db->exec("INSERT INTO bh_activity_schedules (activity_id,venue_id,day_of_week,start_time,end_time) VALUES (2,".(int)$vid.",3,'09:00','10:00')");
    rejects(fn()=>$apply($aid,$location,['postcode'],$p['targets']),'Another activity schedule reference blocks venue edit');
    $db->exec('DELETE FROM bh_activity_schedules WHERE activity_id=2');
    $apply($aid,$location,['postcode'],$p['targets']);
    check($db->query('SELECT postcode FROM bh_venues WHERE id='.(int)$vid)->fetchColumn()==='EX1 1AA','Approved postcode saved on existing venue');
    $select=bh_listing_research_venue_projection(bh_listing_directory_schema($db));
    $row=$db->query('SELECT '.implode(',',$select).' FROM bh_activities a WHERE a.id='.(int)$aid)->fetch(PDO::FETCH_ASSOC);
    check($row['venue_town']==='Exeter'&&$row['venue_postcode']==='EX1 1AA','Worker reads existing venue location via direct layout');

    $db->exec("UPDATE bh_activities SET title='Willow Acorns Baby Sensory' WHERE id=".(int)$aid);
    $directory=bh_discovery_directory_index($db,bh_listing_directory_schema($db));
    $fresh=['title'=>'Willow Acorns Baby Sensory','website'=>'https://different.example/listing','snippet'=>'Classes at EX1 1AA'];
    check((bh_discovery_identity_match($directory,$fresh,null,true)['id']??null)===$aid,'Discovery matches actual direct-venue directory record across URLs');
    // Change ONLY the disposable fixture to exercise junction-only installations.
    $db->exec('ALTER TABLE bh_venues DROP COLUMN activity_id');
    $db->exec('INSERT INTO bh_activity_venues (activity_id,venue_id,is_primary) VALUES (2,2,1)');
    $schema=bh_listing_directory_schema($db);
    $p=bh_listing_research_targets($db,$schema,bh_listing_research_row($db,'bh_activities',2),$location);
    check($p['targets']['postcode']['record_id']===2,'Junction-only exclusive venue can be reviewed');
    $db->exec('INSERT INTO bh_activity_venues (activity_id,venue_id) VALUES (1,2)');
    rejects(fn()=>$apply(2,$location,['postcode'],$p['targets']),'Shared junction venue cannot be approved');
    $db->exec('DELETE FROM bh_activity_venues WHERE activity_id=1 AND venue_id=2');
    $apply(2,$location,['postcode'],$p['targets']);
    $select=bh_listing_research_venue_projection($schema);
    $row=$db->query('SELECT '.implode(',',$select).' FROM bh_activities a WHERE a.id=2')->fetch(PDO::FETCH_ASSOC);
    check($row['venue_postcode']==='EX1 1AA','Worker reads location through existing junction');

    $db->exec("UPDATE bh_activities SET title='Golden Badgers Toddler Music' WHERE id=2");
    $directory=bh_discovery_directory_index($db,bh_listing_directory_schema($db));
    $fresh2=['title'=>'Golden Badgers Toddler Music','website'=>'https://another-directory.example/class','snippet'=>'EX1 1AA'];
    check((bh_discovery_identity_match($directory,$fresh2,null,true)['id']??null)===2,'Discovery matches actual junction-only directory record');

    // Older archive entries must be indexed even with 500+ newer rows.
    $insert=$db->prepare("INSERT INTO bh_listing_check_findings (check_type,finding_type,activity_id,source_url,candidate_json,review_status) VALUES ('discovery','discovery_candidate',NULL,?,?,?)");
    $insert->execute(['https://original.example/listing',json_encode(['title'=>'Older result']),'new']);
    $archiveId=(int)$db->lastInsertId();
    $decision=static function(int $id,bool $restore,?array $identity=null)use($db):void{
        check(bh_discovery_identity_lock($db),'Obtain short discovery identity lock');
        try{$db->beginTransaction();bh_listing_require_transactional($db,['bh_listing_check_findings']);bh_discovery_review_archive($db,$id,$restore,$identity);$db->commit();}
        catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        finally{bh_discovery_identity_unlock($db);}
    };
    $since=(string)$db->query('SELECT NOW()')->fetchColumn();
    $decision($archiveId,false,['title'=>'Woodland Foxes Toddler Club','venue_postcode'=>'EX3 3CC','venue_name'=>'Fox Hall','venue_town'=>'Exeter']);
    for($i=0;$i<501;$i++)$insert->execute(['https://other.example/'.$i,json_encode(['title'=>'Other result '.$i]),'new']);
    $archive=bh_discovery_identity_index();$known=bh_discovery_identity_index();
    bh_discovery_finding_indexes($db,null,$archive,$known);
    $rediscovered=['title'=>'Woodland Foxes Toddler Club','website'=>'https://changed.example/group','snippet'=>'Meet at EX3 3CC'];
    check((bh_discovery_identity_match($archive,$rediscovered)['id']??null)===$archiveId,'Historic archive is not limited to the newest 500 findings');
    $updated=bh_discovery_identity_index();$updatedKnown=bh_discovery_identity_index();
    bh_discovery_finding_indexes($db,$since,$updated,$updatedKnown);
    check(bh_discovery_identity_match($updated,$rediscovered)!==null,'Worker refresh includes newly archived identity during its own run');
    rejects(fn()=>$decision($archiveId,false,[]),'Cannot overwrite archived identity without manual restore');
    $decision($archiveId,true);
    $archive=bh_discovery_identity_index();$known=bh_discovery_identity_index();
    bh_discovery_finding_indexes($db,null,$archive,$known);
    check(bh_discovery_identity_match($archive,$rediscovered)===null,'Restored record is no longer in the archive');
    check((bh_discovery_identity_match($known,$rediscovered)['id']??null)===$archiveId,'Restored record remains in review without spawning duplicates');
    check($db->query('SELECT review_status FROM bh_listing_check_findings WHERE id='.$archiveId)->fetchColumn()==='new','Manual restore reopens original finding');
    check((int)$db->query('SELECT COUNT(*) FROM bh_listing_check_findings')->fetchColumn()===502,'Archive and restore retain original rows, never delete or duplicate them');

    // Multiple confirmed sessions on shared venues use activity-owned schedules.
    $db->exec("INSERT INTO bh_activities(organiser_id,title,slug) VALUES(1,'Shared timetable','shared-timetable')");
    $batchId=(int)$db->lastInsertId();$db->prepare('INSERT INTO bh_activity_venues(activity_id,venue_id) VALUES(?,1),(?,2)')->execute([$batchId,$batchId]);
    $batchRun=static function(array $rows)use($db,$batchId):array{
        $db->beginTransaction();
        try{$q=$db->prepare('SELECT id FROM bh_activities WHERE id=? FOR UPDATE');$q->execute([$batchId]);$q->fetchColumn();$result=bh_listing_append_reviewed_sessions($db,$batchId,$rows);$db->commit();return $result;}
        catch(Throwable $e){$db->rollBack();throw $e;}
    };
    $first=array_replace($baseSession,['venue_id'=>'1']);$second=array_replace($baseSession,['venue_id'=>'2','day_of_week'=>'4']);
    rejects(fn()=>$batchRun([$first,$first]),'Repeated timetable row is refused');
    rejects(fn()=>$batchRun([$first,array_replace($second,['venue_id'=>'999'])]),'Invalid relationship rolls back entire timetable');
    check((int)$db->query('SELECT COUNT(*) FROM bh_activity_schedules WHERE activity_id='.$batchId)->fetchColumn()===0,'Failed timetable batch leaves no partial sessions');
    $savedBatch=$batchRun([$first,$second]);
    check(count($savedBatch)===2&&array_column($savedBatch,'table')===['bh_activity_schedules','bh_activity_schedules'],'Shared venues receive only activity-specific modern schedule rows');
    check((int)$db->query('SELECT COUNT(*) FROM bh_activity_schedules WHERE activity_id='.$batchId)->fetchColumn()===2,'Both reviewed sessions saved atomically');
    rejects(fn()=>$batchRun([$first,$second]),'Cannot replace an already-populated timetable');

    $db->exec('ALTER TABLE bh_organisers DROP COLUMN slug, DROP COLUMN status');
    $before=(int)$db->query('SELECT COUNT(*) FROM bh_organisers')->fetchColumn();
    $db->beginTransaction();rejects(fn()=>bh_listing_create_discovery_draft($db,999,bh_listing_discovery_draft_input(['title'=>'Private new class','organiser_name'=>'Unknown organiser'])),'Legacy organiser without status cannot be created publicly');$db->rollBack();
    check((int)$db->query('SELECT COUNT(*) FROM bh_organisers')->fetchColumn()===$before,'Unreviewable organiser creation leaves existing rows unchanged');

    // Sanitised fixture based on the real staging table shapes (not actual directory records).
    $db->exec("ALTER TABLE bh_activities MODIFY organiser_id BIGINT UNSIGNED NULL, ADD price DECIMAL(10,2) NULL, ADD price_type ENUM('per_session','free') NOT NULL DEFAULT 'per_session'");
    $db->exec("ALTER TABLE bh_venues ADD COLUMN activity_id BIGINT UNSIGNED NULL");
    $db->exec("ALTER TABLE bh_activity_schedules MODIFY venue_id BIGINT UNSIGNED NULL");
    $db->exec("ALTER TABLE bh_sessions ADD price DECIMAL(10,2) NULL");
    $stageDraft=bh_listing_discovery_draft_input(['title'=>'Fixture unassigned draft','organiser_name'=>'Proposed fixture organiser','organiser_website'=>'https://example.org/new-org','venue_name'=>'Fixture new venue','venue_town'=>'Exeter','venue_postcode'=>'EX1 1AA']);
    $organiserCount=(int)$db->query('SELECT COUNT(*) FROM bh_organisers')->fetchColumn();
    $db->beginTransaction();$candidate=bh_listing_create_discovery_draft($db,999,$stageDraft);$db->commit();
    check($candidate['organiser_id']===null&&$candidate['retained_draft_fields']===['organiser_name','organiser_website']&&!$candidate['created_organiser'],'No public organiser created on a schema without private organiser state');
    check((int)$db->query('SELECT COUNT(*) FROM bh_organisers')->fetchColumn()===$organiserCount,'No organiser row created');
    $checkVenue=$db->query('SELECT name,status FROM bh_venues WHERE id='.(int)$candidate['venue_id'])->fetch(PDO::FETCH_ASSOC);
    check($checkVenue['name']==='Fixture new venue','Required venue display name is populated');
    $predicate=bh_listing_public_venue_predicate(bh_listing_directory_schema($db));
    check((int)$db->query('SELECT COUNT(*) FROM bh_venues v WHERE v.id='.(int)$candidate['venue_id'].$predicate)->fetchColumn()===0,'Venue of unassigned private activity does not appear publicly');
    $db->exec("INSERT INTO bh_activities(organiser_id,title,slug,price) VALUES(1,'Fixture existing price','fixture-existing-price',8.50)");
    $legacyPriceId=(int)$db->lastInsertId();$priceSuggestion=['price_from'=>['value'=>'9.00']];
    $priceView=bh_listing_research_targets($db,bh_listing_directory_schema($db),bh_listing_research_row($db,'bh_activities',$legacyPriceId),$priceSuggestion);
    check(isset($priceView['blocked']['price_from']),'Existing actual price blocks new price suggestion');
    $db->exec("INSERT INTO bh_venues(activity_id,venue_name,name,town) VALUES(NULL,'Only linked venue','Only linked venue','Plymouth')");
    $linked=(int)$db->lastInsertId();$db->prepare('INSERT INTO bh_activity_venues(activity_id,venue_id,is_primary) VALUES(?,?,1)')->execute([$legacyPriceId,$linked]);
    $db->prepare("INSERT INTO bh_activity_schedules(activity_id,venue_id,day_of_week,start_time) VALUES(?,NULL,5,'10:00')")->execute([$legacyPriceId]);
    $stageSchema=bh_listing_directory_schema($db);
    $sql='SELECT '.implode(',',bh_listing_research_venue_projection($stageSchema)).' FROM bh_activities a WHERE a.id='.$legacyPriceId;
    check($db->query($sql)->fetch(PDO::FETCH_ASSOC)['venue_town']==='Plymouth','Actual hybrid venue layout falls back to the proven linked venue');
    $loc=bh_listing_research_targets($db,$stageSchema,bh_listing_research_row($db,'bh_activities',$legacyPriceId),['postcode'=>['value'=>'PL1 1AA']]);
    check(($loc['targets']['postcode']['record_id']??0)===$linked,'Exclusive linked ownership with nullable direct and schedule venue supported');
    $db->exec('ALTER TABLE bh_activities MODIFY id BIGINT UNSIGNED NOT NULL,DROP PRIMARY KEY');
    $db->beginTransaction();rejects(fn()=>bh_listing_require_transactional($db,['bh_activities']),'Unindexed activity ID must block writes');$db->rollBack();

}
echo "Directory draft, confirmed timetable, related record and discovery archive tests passed\n";
