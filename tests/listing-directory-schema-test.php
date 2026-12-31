<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/listing-directory-schema.php';
function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$modern=['activity_id','venue_id','day_of_week','start_time','active','end_date'];
$legacy=['venue_id','day_of_week','start_time','price','end_date'];
$direct=['id','activity_id'];
$projection=bh_listing_schedule_projection($modern,$legacy,$direct);
check(count($projection)===6,'Modern and direct legacy projections');
check(bh_listing_schedule_projection([], $legacy, ['id'])===[],'Shared venues alone must never imply activity sessions');
check(count(bh_listing_schedule_projection(['activity_id','venue_id','day_of_week','start_time'],[],['id']))===2,'Modern schedules do not require an active column');
check(!bh_listing_directory_readiness([])['schema_compatible'],'Missing metadata must not report compatibility');

// Metadata from the reported staging shape, with no real host or records.
$legacyType=['columns'=>[['name'=>'check_type','type'=>"enum('health','discovery')"]]];
$newType=['columns'=>[['name'=>'check_type','type'=>"enum('health','discovery','research')"]]];
check(count(bh_listing_research_type_issues(['bh_listing_check_runs'=>$legacyType,'bh_listing_check_findings'=>$legacyType]))===2,'Existing eWebAll enum blocks research');
check(bh_listing_research_type_issues(['bh_listing_check_runs'=>$newType,'bh_listing_check_findings'=>$newType])===[],'Additive enum enables research storage');
check(count(bh_listing_research_type_issues(['bh_listing_check_runs'=>$newType]))===1,'Missing findings type blocks research');
$view=['exists'=>true,'table_type'=>'VIEW','engine'=>null,'columns'=>[['name'=>'id','key'=>'','extra'=>'']]];
$base=['exists'=>true,'table_type'=>'BASE TABLE','engine'=>'InnoDB','columns'=>[['name'=>'id','key'=>'PRI','extra'=>'auto_increment']]];
check(count(bh_listing_directory_write_issues(['bh_activities'=>$view]))===1,'View cannot be treated as writable directory storage');
check(bh_listing_directory_write_issues(['bh_activities'=>$base])===[],'InnoDB base with generated identity passes metadata check');
$base['columns'][0]['extra']='';
check(count(bh_listing_directory_write_issues(['bh_activities'=>$base]))===1,'Missing auto increment is a write compatibility blocker');
// Run SQL projections only against the disposable loopback CI database. No
// application connector, environment credentials, network hosts, or real rows.
// Use ordinary fixture tables in the throwaway CI database: MySQL cannot
// reference one TEMPORARY table multiple times in a single SELECT (error 1137).
// The CI service is destroyed at the end of the job, so no DROP is necessary.
if(getenv('LISTING_CHECKER_TEST_MYSQL')==='1'){
    $db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_checker_test;charset=utf8mb4','root',(string)getenv('MYSQL_PWD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE bh_activities (id INT PRIMARY KEY)');
    $db->exec('CREATE TABLE bh_venues (id INT PRIMARY KEY, activity_id INT NULL)');
    $db->exec('CREATE TABLE bh_activity_schedules (activity_id INT, venue_id INT, day_of_week INT, start_time TIME, active INT, end_date DATE NULL)');
    $db->exec('CREATE TABLE bh_sessions (venue_id INT, day_of_week INT, start_time TIME, price DECIMAL(10,2), end_date DATE NULL)');
    $db->exec('INSERT INTO bh_activities VALUES (1),(2),(3),(4),(5),(6)');
    $db->exec('INSERT INTO bh_venues VALUES (10,1),(20,2),(30,NULL),(40,4)');
    $db->exec("INSERT INTO bh_activity_schedules VALUES (1,10,1,'09:00',1,NULL),(3,30,3,'12:00',1,NULL),(4,40,4,'10:00',1,DATE_SUB(CURDATE(),INTERVAL 1 DAY)),(5,NULL,5,'11:00',1,NULL),(6,999,6,'12:00',1,NULL)");
    $db->exec("INSERT INTO bh_sessions VALUES (10,1,'09:00',9.00,NULL),(20,2,'10:00',0.00,NULL),(30,3,'12:00',8.00,NULL),(40,4,'10:00',7.00,NULL)");
    $rows=$db->query('SELECT a.id,'.implode(',',$projection).' FROM bh_activities a ORDER BY a.id')->fetchAll(PDO::FETCH_ASSOC);
    check((int)$rows[0]['current_schedule_count']===1 && (int)$rows[0]['current_session_count']===0 && (int)$rows[0]['priced_session_count']===0,'Modern schedule overrides legacy rows at same venue');
    check((int)$rows[1]['current_schedule_count']===0 && (int)$rows[1]['current_session_count']===1 && (int)$rows[1]['priced_session_count']===1,'Direct legacy venue with free session recognised');
    check((int)$rows[2]['current_schedule_count']===1 && (int)$rows[2]['current_session_count']===0,'Shared venue schedule belongs only to its explicit activity');
    check((int)$rows[3]['current_schedule_count']===0 && (int)$rows[3]['current_session_count']===0,'Expired schedule does not satisfy current timetable; legacy override preserved');
    check((int)$rows[4]['current_schedule_count']===1,'A valid activity-owned schedule may have no venue assigned');
    check((int)$rows[5]['current_schedule_count']===0,'A broken non-null venue reference does not count as a valid modern timetable');
    $connection=bh_listing_directory_connection($db);
    check($connection['database']==='listing_checker_test' && strlen($connection['connection_fingerprint'])===24,'Connection identity is safe and deterministic');
}
echo "Directory schema and timetable relationship tests passed\n";
