<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/listing-checker-cycle.php';
function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$tz=new DateTimeZone('Europe/London');
$now=new DateTimeImmutable('2026-10-25 02:00:00',$tz);
check(bh_listing_daily_due($now,'2026-10-24','02:00',false),'Next local day due, even across DST');
check(!bh_listing_daily_due($now,'2026-10-25','02:00',false),'Same calendar day must not run again');
check(!bh_listing_daily_due($now->modify('-2 hours'),'','02:00',false),'Wait before start time');
check(bh_listing_daily_due($now,'2026-10-25','02:00',true),'Explicit manual run may bypass calendar guard');
foreach (['','2:00','24:00','12:60','invalid'] as $invalid) {
    check(!bh_listing_daily_due($now,'',$invalid,false),'Invalid schedule must not run');
    check(!bh_listing_daily_due($now,'',$invalid,true),'Invalid schedule must not run manually');
}
$findings=[
 ['finding_type'=>'auto_research_suggestions','review_status'=>'new','candidate_json'=>json_encode(['missing_fields'=>['description','price_from'],'suggested_fields'=>['description'=>['value'=>'Example']]])],
 ['finding_type'=>'auto_research_suggestions','review_status'=>'rejected','candidate_json'=>json_encode(['suggested_fields'=>['booking_url'=>['value'=>'Example']]])],
 ['finding_type'=>'auto_research_no_suggestions','review_status'=>'resolved','candidate_json'=>json_encode(['missing_fields'=>['contact_email']])],
 ['finding_type'=>'auto_research_suggestions','review_status'=>'approved','candidate_json'=>json_encode(['suggested_fields'=>['website'=>['value'=>'Example']]])]
];
check(bh_listing_research_blocked_fields($findings)===['description','contact_email'],'Only pending suggestions and recent researched fields are blocked');
check(bh_listing_price_known('0.00'),'Free is a known price');
check(!bh_listing_price_known(null)&&!bh_listing_price_known(''),'Unknown prices are missing');
check(bh_listing_cursor(['health_cursor'=>'{"title":"A Group","id":9}'],'health')===['A Group',9],'Cursor resumes at exact listing');
check(bh_listing_first_nonblank(['town'=>'  ','venue_town'=>'Exeter'],['town','venue_town'])==='Exeter','Blank direct fields must not hide linked venue values');
foreach (['01234 567890','+44 (0)1234 567890','07890-123456'] as $phone) check(bh_listing_telephone_valid($phone),'Telephone format should be accepted');
foreach (['.......','123456','abc1234567','++447890123456','1234567890123456'] as $phone) check(!bh_listing_telephone_valid($phone),'Malformed phone must be flagged');
check(bh_listing_price_missing(['price_from'=>'0.00'])===false,'Free zero price is not missing');
check(bh_listing_price_missing(['price_from'=>null,'is_free'=>1])===false,'Explicitly free listing is not missing a price');
check(bh_listing_price_missing(['price_from'=>null,'priced_session_count'=>1])===false,'Current priced session satisfies price');
check(bh_listing_price_missing(['price_from'=>null])===true,'Supported blank price is missing');
check(bh_listing_price_missing([])===null,'Unsupported price should not count against completeness');
check(bh_listing_price_missing(['price_from'=>null,'price'=>'12.50'])===false,'Existing legacy price is recognised');
check(bh_listing_price_missing(['price_from'=>null,'price_type'=>'free','is_free'=>0])===false,'Existing explicit legacy free status is recognised');
check(bh_listing_price_missing(['price'=>null])===true,'Legacy-only nullable price is assessable');
check(bh_listing_timetable_missing(['current_schedule_count'=>1,'current_session_count'=>0])===false,'Activity-owned modern schedule satisfies timetable');
check(bh_listing_timetable_missing(['current_session_count'=>1])===false,'Direct legacy session satisfies timetable');
check(bh_listing_timetable_missing(['current_schedule_count'=>0])===true,'Missing supported timetable must be flagged');
check(bh_listing_timetable_missing([])===null,'Unsupported timetable must not count against completeness');
check(bh_listing_manual_health_target([])===0,'No individual request is the default');
check(bh_listing_manual_health_target(['health_manual_target_id'=>'42'])===42,'Exact individual target');
foreach(['','-5','1.5','12junk','99999999999999999999999999999999'] as $raw){
    $rejected=false;try{bh_listing_manual_health_target(['health_manual_target_id'=>$raw]);}catch(InvalidArgumentException $e){$rejected=true;}
    check($rejected,'Malformed manual target must not become a batch or a different activity');
}
check(!bh_listing_worker_window_allowed([],'health',$now),'Disabled worker cannot run individual checks');
check(!bh_listing_worker_window_allowed(['health_enabled'=>'1','health_paused'=>'1'],'health',$now),'Paused worker cannot run individual checks');
check(!bh_listing_worker_window_allowed(['health_enabled'=>'1','window_start'=>'08:00','window_end'=>'09:00'],'health',$now),'Manual target respects its window');
check(bh_listing_worker_window_allowed(['health_enabled'=>'1','window_start'=>'22:00','window_end'=>'04:00'],'health',$now),'Manual check supports an overnight allowed window');
// Run against a temporary table on the disposable CI database only.
if (getenv('LISTING_CHECKER_TEST_MYSQL') === '1') {
    $db = new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_checker_test', 'root', 'root', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TEMPORARY TABLE bh_listing_checker_settings (setting_key VARCHAR(100) PRIMARY KEY, setting_value VARCHAR(255) NOT NULL, CONSTRAINT reject_claim CHECK (setting_key <> 'health_last_scheduled_day' OR setting_value <> '2026-10-25')) ENGINE=InnoDB");
    bh_listing_save_setting($db,'health_enabled','1');
    bh_listing_save_setting($db,'health_run_now','1');
    $failed=false;
    try { bh_listing_claim_day($db,'health',$now); } catch (PDOException $e) { $failed=true; }
    check($failed,'Injected claim write failure must propagate');
    check(! $db->inTransaction(),'Failed claim must roll back');
    check(bh_listing_worker_settings($db)['health_run_now']==='1','Failed claim must preserve manual request');
    $next=$now->modify('+1 day');
    check(bh_listing_claim_day($db,'health',$next),'Manual request must be retryable');
    $saved=bh_listing_worker_settings($db);
    check($saved['health_run_now']==='0' && $saved['health_last_scheduled_day']===$next->format('Y-m-d'),'Successful claim commits both settings');
    check(!bh_listing_claim_day($db,'health',$next),'Second scheduled claim must be rejected');
    $db->exec('DROP TEMPORARY TABLE bh_listing_checker_settings');
    $db->exec("CREATE TEMPORARY TABLE bh_activities (id INT PRIMARY KEY, title VARCHAR(100), status VARCHAR(20))");
    $db->exec("INSERT INTO bh_activities VALUES (1,'Alpha','published'),(2,'Beta','archived'),(3,'Charlie','Closed'),(4,'Delta','trash'),(5,'Echo','deleted'),(6,'Foxtrot',NULL),(7,'Golf','draft')");
    $predicate=bh_listing_external_research_predicate(['id','title','status']);
    check(array_map('intval',$db->query('SELECT a.id FROM bh_activities a WHERE '.$predicate.' ORDER BY a.title,a.id')->fetchAll(PDO::FETCH_COLUMN))===[1,6,7],'External research skips inactive listings while retaining legacy unknown and draft states');
    $db->exec('DROP TEMPORARY TABLE bh_activities');
    $db->exec("CREATE TEMPORARY TABLE bh_activities (id INT PRIMARY KEY, title VARCHAR(100))");
    $db->exec("INSERT INTO bh_activities VALUES (1,'Alpha')");
    check((int)$db->query('SELECT COUNT(*) FROM bh_activities a WHERE '.bh_listing_external_research_predicate(['id','title']))->fetchColumn()===1,'Older schemas without status remain compatible');
    $db->exec('DROP TEMPORARY TABLE bh_activities');
}
echo "Listing checker cycle tests passed\n";
