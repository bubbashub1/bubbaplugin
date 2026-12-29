<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/listing-content-monitor.php';
require_once __DIR__.'/../api/lib/listing-review-filters.php';
function content_check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
function content_refused(callable $fn,string $message): void {$no=false;try{$fn();}catch(DomainException|InvalidArgumentException $e){$no=true;}content_check($no,$message);}
$source='https://willow-music.example/contact';$time='2026-12-29T09:00:00Z';
$row=['id'=>101,'title'=>'Willow Music Group','website'=>$source,'town'=>'Exeter','contact_phone'=>'01392 111111','contact_email'=>'hello@willow-music.example','booking_url'=>'https://willow-music.example/old-booking','price_from'=>'5.00','description'=>'Existing group description'];
$html=static function(string $phone='01392 222222',string $price='5.00',string $session='Mondays at 10 am',string $town='Exeter'): string {
 return '<!doctype html><html><head><meta charset="utf-8"><title>Willow Music Group – '.$town.'</title><meta name="description" content="Music for local families"></head><body><main><h1>Willow Music Group in '.$town.'</h1><p>Contact us on '.$phone.'</p><p>Email hello@willow-music.example</p><p>£'.$price.' per session, term time only.</p><p>'.$session.', booking essential.</p><a href="/book">Book now</a><a href="https://www.instagram.com/willow_music/">Instagram</a><a href="https://facebook.com/willowmusic">Facebook</a></main><footer>Other phone 01392 999999</footer></body></html>';
};
$fields=bh_listing_content_observation($html(),$row,$source,$time);
content_check(($fields['contact_phone']['value']??null)==='01392 222222','Extract single visible contact phone, ignore footer');
content_check(($fields['contact_email']['value']??null)==='hello@willow-music.example','Extract exact visible email');
content_check(($fields['booking_url']['value']??null)==='https://willow-music.example/book','Resolve explicit booking link');
content_check(($fields['price_from']['value']??null)==='5.00'&&str_contains($fields['price_from']['evidence_quote'],'term time only'),'Price preserves qualifiers');
content_check(str_contains($fields['timetable']['evidence_quote']??'','booking essential'),'Timetable preserves qualifiers');
content_check(isset($fields['instagram_url'],$fields['facebook_url']),'Explicit profile links extracted');
content_check(bh_listing_content_observation('', $row,$source,$time)===[],'Unavailable/empty pages cannot create observations');
content_check(bh_listing_content_observation($html(),array_replace($row,['status'=>'archived']),$source,$time)===[],'Archived activities must not create new observations');
content_check(bh_listing_review_kind("changes' OR 1=1")==='all','Unknown category is not injected into SQL');
content_check(bh_listing_content_observation($html(town:'Plymouth'),$row,$source,$time)===[],'Wrong locality fails identity match');
content_check(bh_listing_content_observation($html(),$row,'https://another.example/contact',$time)===[],'Search results or other websites cannot suggest replacements');
$thirdParty=$row;$thirdParty['website']='https://yell.com/willow';
content_check(bh_listing_content_observation($html(),$thirdParty,$thirdParty['website'],$time)===[],'Third-party directory must not be used for replacements');
$ambiguous=str_replace('</main>','<p>Another telephone 01392 333333 and email second@willow-music.example</p></main>',$html());
$ambiguousFields=bh_listing_content_observation($ambiguous,$row,$source,$time);content_check(!isset($ambiguousFields['contact_phone'],$ambiguousFields['contact_email']),'Multiple different values are not selected arbitrarily');
content_check(bh_listing_content_key('contact_phone','+44 (0)1392 222222')===bh_listing_content_key('contact_phone','01392 222222'),'Equivalent phone formats normalized');
$changes=bh_listing_content_candidates($row,$source,$fields,[]);
content_check(isset($changes['contact_phone'],$changes['booking_url'])&&!isset($changes['contact_email'],$changes['price_from'],$changes['timetable']),'First observation suggests only clear populated listing differences');
content_check($changes['contact_phone']['source_changed']===false&&$changes['contact_phone']['current_value']===$row['contact_phone'],'Initial difference is not falsely called a source change');
$changed=bh_listing_content_observation($html('01392 333333','6.00','Tuesdays at 11 am'),$row,$source,$time);
$next=bh_listing_content_candidates($row,$source,$changed,$fields);
content_check($next['contact_phone']['source_changed']===true&&$next['contact_phone']['previous_observed_value']==='01392 222222','Source change stores previous value');
content_check($next['price_from']['manual_only']&&$next['timetable']['manual_only'],'Price and timetable replacements never auto-apply');
content_refused(fn()=>bh_listing_content_approval_plan($row,$next['price_from']),'Price replacement must be manually reviewed');
content_refused(fn()=>bh_listing_content_approval_plan(array_replace($row,['contact_phone'=>'01392 444444']),$next['contact_phone']),'Changed listing snapshot prevents approval');
content_refused(fn()=>bh_listing_content_approval_plan(array_replace($row,['website'=>'https://another.example']),$next['contact_phone']),'Changed source prevents approval');
content_check(bh_listing_content_approval_plan($row,$next['contact_phone'])===['field'=>'contact_phone','value'=>'01392 333333','old_value'=>'01392 111111'],'Only selected exact allowed field can be replaced');
if(getenv('LISTING_CHECKER_TEST_MYSQL')==='1'){
    // Dedicated disposable CI database; no production or staging connector.
    $db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_checker_content_test','root','root',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE bh_activities (id BIGINT UNSIGNED PRIMARY KEY,title VARCHAR(190),website VARCHAR(500),town VARCHAR(120),contact_phone VARCHAR(50),contact_email VARCHAR(254),booking_url VARCHAR(500),price_from DECIMAL(10,2),description TEXT) ENGINE=InnoDB');
    $db->prepare('INSERT INTO bh_activities(id,title,website,town,contact_phone,contact_email,booking_url,price_from,description) VALUES(?,?,?,?,?,?,?,?,?)')->execute(array_values($row));
    $read=static fn()=> $db->query('SELECT * FROM bh_activities WHERE id=101')->fetch(PDO::FETCH_ASSOC);
    $before=$read();
    content_check(bh_listing_content_record($db,$row,$source,$fields)===2,'First direct observation creates two distinct review findings');
    content_check($read()===$before,'Worker observation never changes listing');
    content_check(bh_listing_content_record($db,$row,$source,$fields)===0,'Repeated observation does not duplicate findings');
    $find=static function(string $field,string $status='new')use($db):int{
        $q=$db->prepare("SELECT id,candidate_json FROM bh_listing_check_findings WHERE finding_type='source_content_change' AND review_status=? ORDER BY id DESC");$q->execute([$status]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $f)if((json_decode($f['candidate_json'],true)['field']??null)===$field)return (int)$f['id'];return 0;
    };
    $oldPhone=$find('contact_phone');content_check($oldPhone>0,'First phone review exists');
    content_check(bh_listing_content_record($db,$row,$source,$changed)===3,'New phone, price, and timetable change findings created');
    content_check($find('contact_phone','resolved')===$oldPhone,'Later successful observation supersedes pending phone finding');
    content_check((int)$db->query("SELECT COUNT(*) FROM bh_listing_check_findings WHERE finding_type='source_content_observation'")->fetchColumn()===1,'Reuse one snapshot instead of a new table or per-run history rows');
    content_check($read()===$before,'Second worker observation still never changes listing');
    $phoneId=$find('contact_phone');$priceId=$find('price_from');$bookingId=$find('booking_url');
    $version=static function(int $id)use($db):string{$q=$db->prepare('SELECT candidate_json,review_status FROM bh_listing_check_findings WHERE id=?');$q->execute([$id]);return bh_listing_review_version($q->fetch(PDO::FETCH_ASSOC));};
    content_refused(fn()=>bh_listing_content_approve($db,$phoneId,true,'Tester','stale'),'Stale evidence version cannot be approved');
    content_refused(fn()=>bh_listing_content_approve($db,$oldPhone,true,'Tester',$version($oldPhone)),'Superseded finding cannot be approved');
    content_refused(fn()=>bh_listing_content_approve($db,$phoneId,false,'Tester',$version($phoneId)),'Explicit confirmation required');
    content_refused(fn()=>bh_listing_content_approve($db,$priceId,true,'Tester',$version($priceId)),'Price remains manual only');
    $db->exec("UPDATE bh_activities SET contact_phone='01392 444444' WHERE id=101");
    content_refused(fn()=>bh_listing_content_approve($db,$phoneId,true,'Tester',$version($phoneId)),'Concurrent admin edit prevents replacement');
    $db->exec("UPDATE bh_activities SET contact_phone='01392 111111' WHERE id=101");
    bh_listing_content_approve($db,$phoneId,true,'Tester',$version($phoneId));
    $after=$read();$expected=$before;$expected['contact_phone']='01392 333333';content_check($after===$expected,'Approval applies exactly one selected column and no other fields');
    content_check($find('contact_phone','approved')===$phoneId,'Approval status and evidence retained');
    content_refused(fn()=>bh_listing_content_approve($db,$phoneId,true,'Tester',$version($phoneId)),'Approved finding cannot be replayed');
    $db->prepare("UPDATE bh_listing_check_findings SET review_status='rejected' WHERE id=?")->execute([$bookingId]);
    content_check(bh_listing_content_record($db,$row,$source,$changed)===0,'Rejected and unchanged proposals are not repeated');
    content_check(bh_listing_content_record($db,$row,$source,[])===0&&$read()===$after,'Fetch failure/absence neither deletes data nor creates a change');
    content_check($find('timetable')>0&&$find('price_from')>0,'Manual-only evidence stays available for review');
    // Website availability is a distinct non-closure signal; only repeated failures warn.
    bh_listing_content_record($db,$row,$source,[],'unverified');
    $availability=static fn(string $status):int=>(int)$db->query("SELECT COUNT(*) FROM bh_listing_check_findings WHERE finding_type='source_availability_warning' AND review_status=".$db->quote($status))->fetchColumn();
    content_check($availability('new')===0,'One failed request is not enough to warn');
    bh_listing_content_record($db,$row,$source,[],'unverified');
    content_check($availability('new')===1,'Two failed requests create exactly one non-closure warning');
    bh_listing_content_record($db,$row,$source,[],'unverified');
    content_check($availability('new')===1&&$read()===$after,'Repeated failures do not duplicate or change directory');
    $db->exec("INSERT INTO bh_listing_check_findings(check_type,activity_id,finding_type,review_status) VALUES ('health',101,'activity_running_status','new'),('health',101,'missing_email','new'),('research',101,'auto_research_suggestions','new'),('discovery',101,'manual_research_source','new'),('discovery',NULL,'discovery_candidate','new')");
    $countKind=static function(string $kind) use($db):int{return (int)$db->query("SELECT COUNT(*) FROM bh_listing_check_findings f WHERE ".bh_listing_review_kind_where($kind)." AND f.review_status='new'")->fetchColumn();};
    content_check($countKind('activity')===2&&$countKind('health')===1&&$countKind('research')===2&&$countKind('discovery')===1&&$countKind('changes')===2,'Queue categories show correct scoped counts without snapshots');
    $visible=(int)$db->query('SELECT COUNT(*) FROM bh_listing_check_findings f WHERE '.bh_listing_review_kind_where('all'))->fetchColumn();
    $all=(int)$db->query('SELECT COUNT(*) FROM bh_listing_check_findings')->fetchColumn();
    content_check($visible===$all-1,'Internal snapshot excluded even from all-status review');
    bh_listing_content_record($db,$row,$source,[],'fetched');
    content_check($availability('new')===0&&$availability('resolved')===1,'Successful later fetch resolves availability warning only');
    content_check($countKind('activity')===1&&$countKind('changes')===2,'Closure and manual content findings remain intact');
    content_check($read()===$after,'Availability and content monitoring never write directory fields');
}
echo "Listing content observation, review and approved replacement tests passed\n";
