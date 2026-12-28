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
echo "Listing checker cycle tests passed\n";
