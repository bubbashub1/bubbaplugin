<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/listing-monitor-research-rules.php';

$checks=0;
$assert=static function(bool $condition,string $message)use(&$checks):void{
    $checks++;
    if(!$condition){fwrite(STDERR,"FAIL: {$message}\n");exit(1);}
};
$assert(bh_lmr_extract_candidate('contact_phone','https://example.org/contact','Call us on 01392 123456')==='01392 123456','extracts one UK telephone number');
$assert(bh_lmr_extract_candidate('contact_phone','https://example.org/contact','Call 01392 123456 or 01803 654321')===null,'rejects conflicting telephone values');
$assert(bh_lmr_extract_candidate('contact_email','https://example.org/contact','Email hello@example.org for details')==='hello@example.org','extracts one email address');
$assert(bh_lmr_extract_candidate('contact_email','https://example.org/contact','hello@example.org and team@example.org')===null,'rejects conflicting email values');
$assert(bh_lmr_extract_candidate('facebook_url','https://facebook.com/littleacorns','')==='https://facebook.com/littleacorns','recognises Facebook source URLs');
$assert(bh_lmr_extract_candidate('instagram_url','https://instagram.com/littleacorns','')==='https://instagram.com/littleacorns','recognises Instagram source URLs');
$assert(bh_lmr_extract_candidate('booking_url','https://example.org/bookings','')==='https://example.org/bookings','recognises a booking URL');
$assert(bh_lmr_extract_candidate('booking_url','https://example.org/about','')===null,'does not label an ordinary page as a booking link');
$assert(bh_lmr_extract_candidate('website','https://example.org/','')==='https://example.org/','accepts a valid HTTP source URL');
$assert(bh_lmr_extract_candidate('website','javascript:alert(1)','')===null,'rejects unsafe website schemes');
echo "Listing Monitor research extraction tests passed: {$checks} checks.\n";
