<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/venue-listing-assignment.php';
require_once __DIR__.'/../api/lib/listing-review-version.php';
function venue_check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function venue_refused(callable $call,string $message):void{try{$call();}catch(InvalidArgumentException|DomainException $e){return;}throw new RuntimeException($message);}
$finding=['review_status'=>'new','candidate_json'=>'{"value":"A"}'];$revision=bh_listing_review_version($finding);
bh_listing_require_review_version($finding,$revision);
venue_refused(fn()=>bh_listing_require_review_version(array_replace($finding,['candidate_json'=>'{"value":"B"}']),$revision),'Changed evidence refused');
venue_refused(fn()=>bh_listing_require_review_version(array_replace($finding,['review_status'=>'follow_up']),$revision),'Changed state refused');
venue_refused(fn()=>bh_listing_require_review_version($finding,null),'Missing consent version refused');
if(getenv('LISTING_CHECKER_TEST_MYSQL')!=='1'){echo "Review version tests passed; MySQL fixture skipped\n";exit;}
$db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_checker_venue_test','root',(string)getenv('MYSQL_PWD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE bh_activities(id BIGINT PRIMARY KEY,title VARCHAR(100),status VARCHAR(20)) ENGINE=InnoDB');
$db->exec("INSERT INTO bh_activities VALUES(1,'Original','published'),(2,'Primary','published'),(3,'Ordinary','published'),(4,'Scheduled','published'),(5,'New','draft'),(6,'Archived','archived'),(7,'Booked','published')");
$db->exec('CREATE TABLE bh_venues(id BIGINT PRIMARY KEY,activity_id BIGINT,venue_name VARCHAR(100)) ENGINE=InnoDB');
$db->exec("INSERT INTO bh_venues VALUES(10,1,'Hall')");
venue_refused(fn()=>bh_venue_assignment_state($db,10),'Missing junction table cannot be created by UI');
$db->exec('CREATE TABLE bh_activity_venues(activity_id BIGINT,venue_id BIGINT,is_primary TINYINT DEFAULT 0,notes VARCHAR(100),PRIMARY KEY(activity_id,venue_id),INDEX(venue_id)) ENGINE=InnoDB');
$db->exec("INSERT INTO bh_activity_venues VALUES(2,10,1,'preserve metadata'),(3,10,0,'ordinary'),(4,10,0,'scheduled'),(7,10,0,'booked')");
$db->exec('CREATE TABLE bh_activity_schedules(id BIGINT PRIMARY KEY,activity_id BIGINT,venue_id BIGINT,INDEX(venue_id)) ENGINE=InnoDB');
$db->exec('INSERT INTO bh_activity_schedules VALUES(1,4,10)');
$db->exec('CREATE TABLE bh_booking_slots(id BIGINT PRIMARY KEY,activity_id BIGINT,venue_id BIGINT,INDEX(venue_id)) ENGINE=InnoDB');
$db->exec('INSERT INTO bh_booking_slots VALUES(1,7,10)');
$s=bh_venue_assignment_state($db,10);
venue_check($s['assigned_ids']===[1,2,3,4,7]&&array_keys($s['protected'])===[1,2,4,7],'Original, primary, scheduled and booked links protected');
venue_refused(fn()=>bh_venue_assignment_save($db,10,[1,2,3,4,5,7],'old'),'Stale selection blocked');
venue_refused(fn()=>bh_venue_assignment_save($db,10,[1,2,3,7],$s['version']),'Cannot remove scheduled link');
venue_refused(fn()=>bh_venue_assignment_save($db,10,[1,2,3,4,6,7],$s['version']),'Cannot add archived listing');
venue_refused(fn()=>bh_venue_assignment_save($db,10,[1,2,3,4,7,99],$s['version']),'Missing listing aborts entire assignment');
$r=bh_venue_assignment_save($db,10,[1,2,4,5,7],$s['version']);
venue_check($r['added']===1&&$r['removed']===1,'Only delta applied; protected rows untouched');
venue_check($db->query('SELECT notes FROM bh_activity_venues WHERE activity_id=2')->fetchColumn()==='preserve metadata','Existing primary metadata retained');
venue_check((int)$db->query('SELECT activity_id FROM bh_venues WHERE id=10')->fetchColumn()===1,'Original direct owner intact');
venue_check((int)$db->query('SELECT COUNT(*) FROM bh_activity_schedules')->fetchColumn()===1&&(int)$db->query('SELECT COUNT(*) FROM bh_booking_slots')->fetchColumn()===1,'No timetable or booking modified');
venue_refused(fn()=>bh_venue_assignment_save($db,10,[1,2,3,4,7],$s['version']),'Second reviewer cannot overwrite a newer selection');
$db->beginTransaction();
try{venue_refused(fn()=>bh_venue_assert_legacy_remap_safe($db,[10]),'Old venue deletion/merge blocks connected records');}finally{$db->rollBack();}
echo "Venue assignment and review version fixtures passed\n";
