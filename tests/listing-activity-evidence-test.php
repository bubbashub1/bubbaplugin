<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/listing-activity-evidence.php';
function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$row=['title'=>'Rainbow Rockets'];
$today=new DateTimeImmutable('2026-12-28',new DateTimeZone('Europe/London'));
$html=static function(string $name,string $body,array $data=[]):string{
 return '<html><head><title>'.$name.'</title><script type="application/ld+json">'.json_encode($data).'</script></head><body>'.$body.'</body></html>';
};
$event=['@type'=>'Event','name'=>'Rainbow Rockets','startDate'=>'2027-01-12'];
check(bh_listing_activity_evidence($html('Rainbow Rockets','Welcome!',$event),$row,$today)['assessment']==='recent_or_future_event','Matching recent event is evidence');
check(bh_listing_activity_evidence($html('Rainbow Rockets','Copyright 2026'),$row,$today)['assessment']==='unverified','Copyright date cannot establish activity');
check(bh_listing_activity_evidence($html('Other Group','Permanently closed'),$row,$today)['assessment']==='unverified','Unrelated closure ignored');
check(bh_listing_activity_evidence($html('Rainbow Rockets','This group is no longer running'),$row,$today)['assessment']==='possible_closure','Explicit closure language only creates a review lead');
$event['eventStatus']='https://schema.org/EventCancelled';
check(bh_listing_activity_evidence($html('Rainbow Rockets','Welcome!',$event),$row,$today)['assessment']==='unverified','Cancelled event not positive evidence');
echo "Activity evidence tests passed\n";
