<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/listing-research-approval.php';
function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
function rejects(callable $f,string $message):void {try{$f();}catch(InvalidArgumentException|DomainException $e){return;}throw new RuntimeException($message);}
$activity=['description'=>null,'price_from'=>null,'booking_url'=>null];
$suggestions=['description'=>['value'=>'A group for toddlers'],'price_from'=>['value'=>'0.00'],'booking_url'=>['value'=>'https://example.org/book']];
check(bh_listing_approval_plan($activity,$suggestions,['price_from'])===['price_from'=>'0.00'],'Only ticked field should be applied, free is valid');
rejects(fn()=>bh_listing_approval_plan(['price_from'=>null,'is_free'=>1],$suggestions,['price_from']),'Explicitly free listing must never acquire a researched price');
rejects(fn()=>bh_listing_approval_plan(['price_from'=>'2.00'],$suggestions,['price_from']),'Cannot overwrite existing price');
rejects(fn()=>bh_listing_approval_plan(['price_from'=>null,'price'=>'5.00'],$suggestions,['price_from']),'Do not add a conflicting price when a legacy price already exists');
rejects(fn()=>bh_listing_approval_plan(['price_from'=>null,'price_type'=>'free'],$suggestions,['price_from']),'Legacy free status prevents an incompatible price');
rejects(fn()=>bh_listing_approval_plan(['description'=>null,'short_description'=>'Existing'],$suggestions,['description']),'Description fallback must be preserved');
rejects(fn()=>bh_listing_approval_plan($activity,$suggestions,['price_from','price_from']),'Reject duplicate fields');
rejects(fn()=>bh_listing_approval_plan(['status'=>null],['status'=>['value'=>'published']],['status']),'Never allow publishing or arbitrary field writes');
rejects(fn()=>bh_listing_approval_plan($activity,$suggestions,['website']),'Reject missing schema field and missing suggestion');
rejects(fn()=>bh_listing_approval_value('booking_url','javascript:alert(1)'),'Reject unsafe link');
rejects(fn()=>bh_listing_approval_value('price_from','-3'),'Reject negative price');
echo "Listing research approval tests passed\n";
