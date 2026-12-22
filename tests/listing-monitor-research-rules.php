<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/listing-monitor-research-rules.php';

$checks=0;
$assert=static function(bool $condition,string $message)use(&$checks):void{
    $checks++;
    if(!$condition){fwrite(STDERR,"FAIL: {$message}\n");exit(1);}
};

$html=<<<'HTML'
<!doctype html><html><head><title>Little Acorns Playgroup Exeter</title><meta name="description" content="Little Acorns Playgroup in Exeter."></head>
<body><p>Little Acorns Playgroup welcomes families in Exeter.</p>
<a href="tel:01392 123456">Call us</a>
<a href="mailto:hello@example.org">Email</a>
<a href="https://www.facebook.com/littleacorns">Facebook</a>
<a href="https://www.instagram.com/littleacorns/">Instagram</a>
<a href="/bookings">Book a place</a></body></html>
HTML;
$phone=bh_lmr_extract_page_candidate('contact_phone','https://example.org/contact',$html);
$assert(($phone['value']??'')==='01392 123456','extracts telephone from fetched page content');
$assert(str_contains((string)($phone['evidence']??''),'Telephone link'),'retains explicit telephone evidence');
$email=bh_lmr_extract_page_candidate('contact_email','https://example.org/contact',$html);
$assert(($email['value']??'')==='hello@example.org','extracts email from fetched page content');
$facebook=bh_lmr_extract_page_candidate('facebook_url','https://example.org/contact',$html);
$assert(($facebook['value']??'')==='https://www.facebook.com/littleacorns','extracts an explicit organisation social link from fetched page');
$booking=bh_lmr_extract_page_candidate('booking_url','https://example.org/contact',$html);
$assert(($booking['value']??'')==='https://example.org/bookings','extracts and resolves a booking link from fetched page');
$website=bh_lmr_extract_page_candidate('website','https://littleacorns.example/','<html><head><title>Little Acorns Playgroup Exeter</title></head><body>Little Acorns Playgroup Exeter</body></html>');
$assert(($website['value']??'')==='https://littleacorns.example/','uses the successfully fetched page as a website candidate');
$assert(bh_lmr_extract_page_candidate('contact_phone','https://example.org/','<html><body>No contact details here</body></html>')===null,'does not create a value when fetched page has no explicit phone');
$assert(bh_lmr_matches_activity_identity('Little Acorns Playgroup','Exeter','Little Acorns Playgroup Exeter','Welcome to Little Acorns in Exeter.'),'matches the organisation and locality on fetched page');
$assert(!bh_lmr_matches_activity_identity('Little Acorns Playgroup','Exeter','Little Acorns Playgroup Plymouth','Welcome to Little Acorns in Plymouth.'),'rejects a same-name organisation in another town');
$assert(!bh_lmr_matches_activity_identity('Little Acorns Playgroup','Exeter','Community Centre','Unrelated content'),'rejects a page without an organisation-name match');
$assert(!bh_lmr_matches_activity_identity('Little Acorns Playgroup','Exeter','Community Centre','Unrelated content'),'does not let a matching search-result title substitute for page identity');

echo "Listing Monitor fetched-page research tests passed: {$checks} checks.\n";
