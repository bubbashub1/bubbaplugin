<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/lib/research-evidence.php';

$cases = [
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
exit($failed === 0 ? 0 : 1);
