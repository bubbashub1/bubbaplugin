<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/lib/research-evidence.php';

$cases = [
    ['direct HTTPS result', bh_research_search_result_url('https://example.com/classes'), 'https://example.com/classes'],
    ['wrapped Bing result', bh_research_search_result_url('https://www.bing.com/ck/a?u=a1'.rtrim(strtr(base64_encode('https://example.com/classes'), '+/', '-_'), '=')), 'https://example.com/classes'],
    ['malformed result', bh_research_search_result_url('https://www.bing.com/ck/a?u=unknown'), null],
    ['HTTP result', bh_research_search_result_url('http://example.com/classes'), null],
    ['single remaining request cannot fund verification', bh_research_can_search(9,10), false],
    ['two remaining requests can fund search and verification', bh_research_can_search(8,10), true],
    ['one-request budget cannot advance research cursor', bh_research_can_search(0,1), false],
    ['incomplete query plan cannot suppress research', bh_research_attempt_complete(1,2,1,1,1), false],
    ['failed or truncated page fetch cannot suppress research', bh_research_attempt_complete(2,2,3,2,1), false],
    ['no matching page cannot borrow earlier listing evidence', bh_research_attempt_complete(2,2,2,2,0), false],
    ['complete no-results search can retry in seven days', bh_research_attempt_complete(2,2,0,0,0), true],
    ['complete verified page search can retry missing fields in seven days', bh_research_attempt_complete(2,2,2,2,1), true],
    ['tokens', bh_research_identity_tokens(['title'=>'Baby sensory class','organiser_organisation_name'=>'Little Acorns']), ['sensory','little','acorns']],
    ['page matches organiser', bh_research_page_matches_identity('Little Acorns | Baby Classes','Friendly sessions for local families',['little','acorns']), true],
    ['page rejects generic wording', bh_research_page_matches_identity('Baby classes for everyone','Fun activities for children',['little','acorns']), false],
    ['page needs meaningful overlap', bh_research_page_matches_identity('Little Acorns','Local classes',['little','acorns','sensory','dance']), false],
    ['host matches organiser', bh_research_host_matches_identity('www.little-acorns.co.uk',['little','acorns']), true],
    ['hyphenated host matches complete words', bh_research_host_matches_identity('little-acorns.example.co.uk',['little','acorns']), true],
    ['host rejects partial token collision', bh_research_host_matches_identity('www.cornish-classes.co.uk',['acorns']), false],
    ['directory host does not match organiser', bh_research_host_matches_identity('www.yell.com',['little','acorns']), false],
    ['website confidence requires domain match', bh_research_evidence_confidence('website', false), 0],
    ['website confidence for matching domain', bh_research_evidence_confidence('website', true), 90],
    ['third party email confidence lower', bh_research_evidence_confidence('contact_email', false), 70],
    ['organiser email confidence higher', bh_research_evidence_confidence('contact_email', true), 85],
];

$failed = 0;
foreach ($cases as [$label, $actual, $expected]) {
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL {$label}: got " . var_export($actual, true) . ", expected " . var_export($expected, true) . "\n");
        $failed++;
    } else echo "PASS {$label}\n";
}
$queryVariants = bh_research_build_queries([
    'title'=>'Baby Sensory with Little Acorns',
    'organiser_organisation_name'=>'Little Acorns',
    'town'=>'Southampton',
    'region'=>'Hampshire',
    'category'=>'Baby classes',
]);
if (count($queryVariants) !== 2) { fwrite(STDERR, "FAIL two focused research queries are built\\n"); $failed = 1; }
else echo "PASS two focused research queries are built\\n";
if (str_contains(implode(' ', $queryVariants), 'Bubba Hub')) { fwrite(STDERR, "FAIL platform name excluded from research queries\\n"); $failed = 1; }
else echo "PASS platform name excluded from research queries\\n";
if (count(bh_research_build_queries(['title'=>'Only activity'])) !== 1) { fwrite(STDERR, "FAIL one useful query built without organiser\\n"); $failed = 1; }
else echo "PASS one useful query built without organiser\\n";

if (bh_research_normalise_https_link('/book-now', 'https://littleacorns.example/classes') !== 'https://littleacorns.example/book-now') { fwrite(STDERR, "FAIL relative HTTPS booking link resolved safely\\n"); $failed = 1; }
else echo "PASS relative HTTPS booking link resolved safely\\n";
if (bh_research_normalise_https_link('javascript:alert(1)', 'https://littleacorns.example/') !== '') { fwrite(STDERR, "FAIL javascript link rejected\\n"); $failed = 1; }
else echo "PASS javascript link rejected\\n";
if (bh_research_normalise_https_link('http://booking.example/') !== '') { fwrite(STDERR, "FAIL insecure HTTP link rejected\\n"); $failed = 1; }
else echo "PASS insecure HTTP link rejected\\n";
if (bh_research_normalise_https_link('https://user:pass@booking.example/') !== '') { fwrite(STDERR, "FAIL credential-bearing link rejected\\n"); $failed = 1; }
else echo "PASS credential-bearing link rejected\\n";
if (class_exists('DOMDocument')) {
    $page = bh_research_extract_page_evidence('<html><head><title>Little Acorns</title><meta name="description" content="Local classes"></head><body><nav>Irrelevant menu email menu@example.test</nav><main>Contact hello@example.test for sessions.</main><script>ignore@example.test</script><footer>Footer phone 02000000000</footer></body></html>');
    if ($page['title'] !== 'Little Acorns' || $page['description'] !== 'Local classes') { fwrite(STDERR, "FAIL page title and description extracted\\n"); $failed = 1; }
    else echo "PASS page title and description extracted\\n";
    if (str_contains($page['text'], 'menu@example.test') || str_contains($page['text'], 'ignore@example.test') || str_contains($page['text'], '02000000000')) { fwrite(STDERR, "FAIL non-content page regions excluded\\n"); $failed = 1; }
    else echo "PASS non-content page regions excluded\\n";
    if (!str_contains($page['text'], 'hello@example.test')) { fwrite(STDERR, "FAIL main page content retained\\n"); $failed = 1; }
    else echo "PASS main page content retained\\n";
}


exit($failed === 0 ? 0 : 1);
