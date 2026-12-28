<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/listing-directory-write.php';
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
    $db->exec("CREATE TABLE bh_organisers (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,organisation_name VARCHAR(190) NOT NULL,slug VARCHAR(190) UNIQUE NOT NULL,website VARCHAR(255) NULL,status ENUM('draft','pending','published','suspended') NOT NULL DEFAULT 'draft') ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_activities (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,organiser_id BIGINT UNSIGNED NOT NULL,title VARCHAR(190) NOT NULL,slug VARCHAR(190) UNIQUE NOT NULL,description TEXT NULL,category VARCHAR(120) NULL,age_range VARCHAR(255) NULL,price_from DECIMAL(10,2) NULL,booking_url VARCHAR(500) NULL,status ENUM('draft','pending','published','archived') NOT NULL DEFAULT 'draft') ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_venues (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,activity_id BIGINT UNSIGNED NOT NULL,venue_name VARCHAR(190) NOT NULL,address TEXT NULL,town VARCHAR(120) NULL,region VARCHAR(120) NULL,postcode VARCHAR(20) NULL) ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_sessions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,venue_id BIGINT UNSIGNED NOT NULL,day_of_week TINYINT NOT NULL,start_time TIME NOT NULL,end_time TIME NULL,duration_minutes SMALLINT NULL,frequency VARCHAR(80) NULL DEFAULT 'weekly',term_time_only TINYINT NOT NULL DEFAULT 0,start_date DATE NULL,end_date DATE NULL) ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_activity_schedules (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,activity_id BIGINT UNSIGNED NOT NULL,venue_id BIGINT UNSIGNED NOT NULL,day_of_week TINYINT NOT NULL,start_time TIME NOT NULL,end_time TIME NULL,term_time_only TINYINT NOT NULL DEFAULT 0,active TINYINT NOT NULL DEFAULT 1,start_date DATE NULL,end_date DATE NULL) ENGINE=InnoDB");
    $db->exec("CREATE TABLE bh_listing_check_findings (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB");
    $db->exec("INSERT INTO bh_organisers (organisation_name,slug,status,website) VALUES ('Existing organiser','existing','published','https://example.org/original')");
    $db->exec("INSERT INTO bh_activities (organiser_id,title,slug,status) VALUES (1,'Existing class','existing-class','published'),(1,'Other class','other-class','published')");
    $db->exec("INSERT INTO bh_venues (activity_id,venue_name,town) VALUES (1,'First hall','Exeter'),(2,'Other hall','Exeter')");

    $draft=bh_listing_discovery_draft_input(['title'=>'New craft group','organiser_id'=>'1','website'=>'https://example.org/craft','venue_name'=>'Craft hall','venue_town'=>'Exeter','venue_address'=>'10 High Street']);
    $db->beginTransaction();$created=bh_listing_create_discovery_draft($db,123,$draft);$db->commit();
    $aid=$created['activity_id'];$vid=$created['venue_id'];
    check($created['organiser_id']===1&&!$created['created_organiser']&&$vid>0,'Existing organiser associated and new owned venue created');
    check($created['retained_draft_fields']===['website'],'Unsupported activity website preserved for review');
    check($db->query('SELECT status FROM bh_activities WHERE id='.(int)$aid)->fetchColumn()==='draft','Discovery never publishes');
    check((int)$db->query('SELECT activity_id FROM bh_venues WHERE id='.(int)$vid)->fetchColumn()===$aid,'Venue belongs to newly created activity');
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
}
echo "Directory draft and confirmed timetable tests passed\n";
