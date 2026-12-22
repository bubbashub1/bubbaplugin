<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/listing-monitor-content-rules.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

if (!class_exists(DOMDocument::class)) {
    fwrite(STDERR, "DOM extension is required for Listing Monitor content-rule tests.\n");
    exit(2);
}
$html = <<<'HTML'
<!doctype html><html><head>
<title>Little Acorns Playgroup</title>
<meta name="description" content="Friendly weekly toddler sessions in Exeter.">
</head><body>
<a href="tel:01392 123456">Call us</a>
<a href="mailto:hello@example.org">Email</a>
<a href="https://www.facebook.com/littleacorns">Facebook</a>
<a href="https://www.instagram.com/littleacorns/">Instagram</a>
<a href="/bookings">Book a place</a>
<a href="javascript:alert(1)">Ignore</a>
</body></html>
HTML;
$extracted = bh_lmc_extract_page_fields($html, 'https://example.org/about');
$fields = $extracted['fields'];
$assert(bh_lmc_absolute_url('/bookings', 'https://example.org/about') === 'https://example.org/bookings', 'resolves root-relative links');
$assert(($fields['title'] ?? '') === 'Little Acorns Playgroup', 'extracts page title');
$assert(($fields['description'] ?? '') === 'Friendly weekly toddler sessions in Exeter.', 'extracts metadata description');
$assert(($fields['contact_phone'] ?? '') === '01392 123456', 'extracts explicit telephone link');
$assert(($fields['contact_email'] ?? '') === 'hello@example.org', 'extracts explicit email link');
$assert(($fields['facebook_url'] ?? '') === 'https://www.facebook.com/littleacorns', 'extracts Facebook link');
$assert(($fields['instagram_url'] ?? '') === 'https://www.instagram.com/littleacorns/', 'extracts Instagram link');
$assert(($fields['booking_url'] ?? '') === 'https://example.org/bookings', 'resolves relative booking link');
$assert(isset($extracted['evidence']['contact_phone']), 'retains evidence for extracted phone');


$structuredHtml = <<<'HTML'
<html><head><script type="application/ld+json">{
  "@context":"https://schema.org",
  "@type":"LocalBusiness",
  "openingHoursSpecification":[{"@type":"OpeningHoursSpecification","dayOfWeek":"https://schema.org/Monday","opens":"09:00","closes":"17:00"}],
  "eventSchedule":{"@type":"Schedule","byDay":"https://schema.org/Tuesday","startTime":"10:00","endTime":"11:30","repeatFrequency":"P1W"}
}</script></head><body>Structured timetable</body></html>
HTML;
$structured = bh_lmc_extract_page_fields($structuredHtml, 'https://example.org/times');
$assert(str_contains((string)($structured['fields']['opening_times'] ?? ''), 'Monday: 09:00–17:00'), 'extracts explicit structured opening hours');
$assert(str_contains((string)($structured['fields']['session_information'] ?? ''), 'Tuesday P1W: 10:00–11:30'), 'extracts explicit structured event schedule');
$assert(isset($structured['evidence']['session_information']), 'retains structured schedule evidence');

$ambiguous = '<html><body><a href="tel:01234 567890">Call</a><a href="tel:09876 543210">Phone</a></body></html>';
$ambiguousFields = bh_lmc_extract_page_fields($ambiguous, 'https://example.org/');
$assert(!isset($ambiguousFields['fields']['contact_phone']), 'does not choose between conflicting telephone links');

$empty = bh_lmc_extract_page_fields('', 'https://example.org/');
$assert($empty['fields'] === [], 'empty page returns no suggestions');
$assert(bh_lmc_absolute_url('javascript:alert(1)', 'https://example.org/') === null, 'rejects script URLs');
$assert(bh_lmc_absolute_url('https://user:pass@example.org/', 'https://example.org/') === null, 'rejects credential-bearing URLs');


$comparison = bh_lmc_compare_page_fields(
    ['description'=>'Old description','contact_phone'=>'01392 123456','contact_email'=>'hello@example.org'],
    ['description'=>'New description','contact_phone'=>'01392 123456','contact_email'=>'new@example.org'],
    ['description'=>'Old description','contact_phone'=>'01392 123456','contact_email'=>'hello@example.org'],
    ['description'=>'Meta description: New description','contact_email'=>'mailto:new@example.org']
);
$assert(($comparison['changes']['description'] ?? '') === 'New description', 'detects a changed source description');
$assert(($comparison['changes']['contact_email'] ?? '') === 'new@example.org', 'detects a changed source email');
$assert(!isset($comparison['changes']['contact_phone']), 'ignores unchanged source fields');
$assert(isset($comparison['evidence']['contact_email']), 'retains field-specific change evidence');


$baselineMissing = bh_lmc_find_missing_live_fields(
    ['description'=>'Website description','contact_phone'=>'01392 123456','opening_times'=>'Monday: 09:00–17:00'],
    ['description'=>'Existing listing description','contact_phone'=>'','opening_times'=>''],
    ['description'=>'Meta description: Website description','contact_phone'=>'Telephone link: 01392 123456','opening_times'=>'Structured hours']
);
$assert(($baselineMissing['changes']['contact_phone'] ?? '') === '01392 123456', 'first website baseline suggests explicit missing contact details');
$assert(!isset($baselineMissing['changes']['description']), 'first website baseline does not overwrite an existing description');
$assert(($baselineMissing['changes']['opening_times'] ?? '') === 'Monday: 09:00–17:00', 'first website baseline suggests structured times missing from the listing');
$assert(isset($baselineMissing['evidence']['opening_times']), 'first-baseline suggestions retain field evidence');

$addedField = bh_lmc_compare_page_fields(
    ['contact_phone'=>''],
    ['contact_phone'=>'01392 654321'],
    ['contact_phone'=>'']
);
$assert(($addedField['changes']['contact_phone'] ?? '') === '01392 654321', 'detects a newly added source field after the baseline snapshot');

$missingPreviousField = bh_lmc_compare_page_fields([], ['contact_phone'=>'01392 111222'], ['contact_phone'=>'']);
$assert(($missingPreviousField['changes']['contact_phone'] ?? '') === '01392 111222', 'safely handles a field missing from an older snapshot');
$legacySnapshot = bh_lmc_compare_page_fields(['phone'=>'01392 123456'], ['contact_phone'=>'01392 654321'], ['contact_phone'=>'']);
$assert(($legacySnapshot['changes']['contact_phone'] ?? '') === '01392 654321', 'compares telephone values from snapshots created before the contact_phone mapping');

$alreadyCurrent = bh_lmc_compare_page_fields(
    ['contact_phone'=>'01392 123456'],
    ['contact_phone'=>'01392 654321'],
    ['contact_phone'=>'01392 654321']
);
$assert($alreadyCurrent['changes'] === [], 'does not suggest a value already on the live listing');
$removed = bh_lmc_compare_page_fields(
    ['contact_phone'=>'01392 123456'],
    [],
    ['contact_phone'=>'01392 123456']
);
$assert($removed['changes'] === [], 'does not infer a deletion from a missing source field');

echo "Listing Monitor content extraction tests passed: {$checks} checks.\n";
