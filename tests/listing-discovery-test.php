<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/lib/discovery.php';
require_once __DIR__ . '/../api/lib/discovery-evidence.php';
require_once __DIR__ . '/../api/lib/listing-discovery-identity.php';

$tests = 0;
$assert = static function (bool $condition, string $message) use (&$tests): void {
    $tests++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$queries = bh_discovery_build_queries('baby sensory', 'Devon OR Cornwall');
$assert(count($queries) === 3, 'three distinct query patterns are generated');
$assert(str_contains($queries[0], 'family baby toddler activity class'), 'first query retains broad activity terms');
$assert(str_contains($queries[1], '"baby sensory"'), 'second query uses exact phrase matching');
$assert(str_contains($queries[2], 'timetable booking venue organiser'), 'third query targets practical organiser details');
$assert(bh_discovery_build_queries('', 'Devon') === [], 'blank terms are ignored');
$assert(bh_discovery_build_queries('baby groups', '') === [], 'blank location scopes are ignored');
$budgets = bh_discovery_request_budgets(30);
$assert($budgets === ['search'=>21,'verification'=>9,'total'=>30], 'request budget reserves a bounded share for page verification');
$smallBudgets = bh_discovery_request_budgets(2);
$assert($smallBudgets === ['search'=>1,'verification'=>1,'total'=>2], 'small request budgets still permit one verification request');
$assert(array_sum([$budgets['search'],$budgets['verification']]) === $budgets['total'], 'search and verification budgets never exceed the configured limit');

$rotated = bh_discovery_rotate_queries($queries, 1);
$assert(array_keys($rotated) === [1, 2, 0], 'query rotation preserves original variant identifiers');
$assert($rotated[1] === $queries[1], 'query rotation starts at the selected variant');
$assert(bh_discovery_rotate_queries($queries, 3) === $queries, 'query rotation wraps after all variants');

$canonical = bh_discovery_canonicalize_url('HTTPS://Example.COM:443/classes/?utm_source=bing&b=2&a=1&fbclid=abc');
$assert($canonical === 'https://example.com/classes?a=1&b=2', 'canonical URL lowercases host, removes default port/tracking and sorts query parameters');
$assert(bh_discovery_canonicalize_url('http://example.com:80/') === 'http://example.com/', 'default HTTP port is removed');
$assert(bh_discovery_canonicalize_url('ftp://example.com/file') === null, 'non-web protocols are rejected');
$assert(bh_discovery_canonicalize_url('https://user:pass@example.com/') === null, 'userinfo URLs are rejected');
$assert(bh_discovery_canonicalize_url('https://bad..example.com/') === null, 'malformed hostnames are rejected');
$assert(bh_discovery_canonicalize_url('https://example.com/?tag=a&tag=b') !== bh_discovery_canonicalize_url('https://example.com/?tag=b&tag=a'), 'repeated query parameter order is preserved');

$target = 'https://example.org/classes?event=1';
$encoded = 'a1' . rtrim(strtr(base64_encode($target), '+/', '-_'), '=');
$bing = 'https://www.bing.com/ck/a?u=' . rawurlencode($encoded);
$assert(bh_discovery_unwrap_search_url($bing) === $target, 'Bing a1 redirect is decoded to its validated destination');
$assert(bh_discovery_unwrap_search_url($target) === $target, 'ordinary result URLs are retained');
$assert(bh_discovery_unwrap_search_url('https://www.bing.com/ck/a?u=invalid') === null, 'unrecognised Bing redirect forms are skipped');
$assert(bh_discovery_unwrap_search_url('javascript:alert(1)') === null, 'unsafe result schemes are rejected');

$assert(bh_discovery_tokens('Baby sensory classes in Southampton') === ['baby','sensory','southampton'], 'tokenisation removes generic activity words');

$baseCandidate = [
    'title' => 'Little Explorers baby sensory classes',
    'canonical_website' => 'https://littleexplorers.example/classes',
    'verification' => ['page_title' => 'Little Explorers | Baby Sensory', 'schema_names' => ['Little Explorers'], 'schema_locations' => ['Southampton', 'Hampshire']],
];
$sameHostCandidate = [
    'title' => 'Little Explorers weekly sessions',
    'canonical_website' => 'https://www.littleexplorers.example/timetable',
    'verification' => ['page_title' => 'Little Explorers Timetable', 'schema_names' => ['Little Explorers'], 'schema_locations' => ['Southampton']],
];
$sameHostMatch = bh_discovery_compare_candidates($baseCandidate, $sameHostCandidate);
$assert(($sameHostMatch['match_type'] ?? '') === 'same_website', 'same organiser on another path and www hostname is flagged');

$multiNameCandidate = $sameHostCandidate;
$multiNameCandidate['verification']['schema_names'] = ['Baby Sensory Southampton', 'Little Explorers'];
$multiNameMatch = bh_discovery_compare_candidates($baseCandidate, $multiNameCandidate);
$assert(($multiNameMatch['match_type'] ?? '') === 'same_website', 'distinct JSON-LD event and organiser names are compared independently');

$crossDomainCandidate = [
    'title' => 'Little Explorers Southampton',
    'canonical_website' => 'https://little-explorers-classes.example/',
    'verification' => ['page_title' => 'Little Explorers', 'schema_names' => ['Little Explorers'], 'schema_locations' => ['Southampton']],
];
$crossDomainMatch = bh_discovery_compare_candidates($baseCandidate, $crossDomainCandidate);
$assert(($crossDomainMatch['match_type'] ?? '') === 'same_name_and_location', 'same organiser name and structured location across domains is flagged');
$genericCandidate = [
    'title' => 'Baby sensory classes',
    'canonical_website' => 'https://another.example/',
    'verification' => ['page_title' => 'Baby Sensory Classes', 'schema_names' => [], 'schema_locations' => ['Southampton']],
];
$assert(bh_discovery_compare_candidates($baseCandidate, $genericCandidate) === null, 'generic activity wording alone does not trigger duplicate matching');
$differentOrganiser = [
    'title' => 'Little Learners',
    'canonical_website' => 'https://learners.example/',
    'verification' => ['page_title' => 'Little Learners', 'schema_names' => ['Little Learners'], 'schema_locations' => ['Southampton']],
];
$assert(bh_discovery_compare_candidates($baseCandidate, $differentOrganiser) === null, 'similar but distinct organiser names are not grouped');
$otherTown = $crossDomainCandidate;
$otherTown['verification']['schema_locations'] = ['Leeds'];
$assert(bh_discovery_compare_candidates($baseCandidate, $otherTown) === null, 'different structured locations prevent cross-domain duplicate matching');
$noStructuredLocation = $crossDomainCandidate;
$noStructuredLocation['verification']['schema_locations'] = [];
$assert(bh_discovery_compare_candidates($baseCandidate, $noStructuredLocation) === null, 'cross-domain name matches without corroborating location are not flagged');

$html = '<!doctype html><html><head><title>Baby Sensory Southampton</title><meta name="description" content="Weekly baby sensory sessions in Southampton and Hampshire."><script type="application/ld+json">{"@context":"https://schema.org","@type":"LocalBusiness","name":"Little Explorers","description":"Baby sensory classes","address":{"@type":"PostalAddress","addressLocality":"Southampton","addressRegion":"Hampshire"}}</script></head><body><nav>Menu</nav><main><h1>Baby sensory sessions</h1><p>Join our weekly baby sensory classes in Southampton.</p></main><footer>Footer content should not affect matching</footer></body></html>';
$evidence = bh_discovery_extract_page_evidence($html);
$assert(($evidence['page_title'] ?? '') === 'Baby Sensory Southampton', 'page title is extracted');
$assert(str_contains((string)($evidence['description'] ?? ''), 'Southampton'), 'meta description is extracted');
$assert(in_array('LocalBusiness', $evidence['schema_types'] ?? [], true), 'JSON-LD business type is extracted');
$assert(in_array('Southampton', $evidence['schema_locations'] ?? [], true), 'JSON-LD locality is extracted');
$assert(!str_contains((string)($evidence['text_excerpt'] ?? ''), 'Footer content'), 'navigation and footer text are excluded from page evidence');
$localAssessment = bh_discovery_assess_page_evidence('baby sensory', ['Southampton'], $evidence);
$assert($localAssessment['relevance_level'] === 'strong', 'matching activity and location evidence produce strong relevance signals');
$assert($localAssessment['region_match_found'] === true, 'matching region is identified');
$wrongArea = bh_discovery_assess_page_evidence('baby sensory', ['Leeds'], $evidence);
$assert($wrongArea['region_match_found'] === false, 'a different requested area is not marked as matched');
$assert($wrongArea['relevance_level'] !== 'strong', 'strong relevance requires a requested region match');
$allAreas = bh_discovery_assess_page_evidence('baby sensory', ['all'], $evidence);
$assert($allAreas['relevance_level'] === 'strong', 'all-area searches do not require a named-region match');
$weak = bh_discovery_assess_page_evidence('forest school', ['Southampton'], ['page_title'=>'Yoga studio','description'=>'Yoga classes','text_excerpt'=>'Join our yoga sessions','schema_types'=>[]]);
$assert($weak['relevance_level'] === 'weak', 'unrelated page content receives weak relevance signals');


// Archive and directory matching must never use a search region or an
// organiser's generic identity as proof of a particular group.
$archive=bh_discovery_identity_index();
$archived=['title'=>'Old directory result','website'=>'https://directory.example/groups/old?utm_source=test','archive_identity'=>['title'=>'Willow Acorns Baby Sensory','venue_postcode'=>'EX1 1AA','venue_town'=>'Exeter','venue_name'=>'Oak Hall']];
bh_discovery_identity_add($archive,$archived,['kind'=>'archive','id'=>8,'title'=>'Willow Acorns Baby Sensory','source_url'=>$archived['website']]);
$alternate=['title'=>'WILLOW ACORNS – Baby Sensory','website'=>'https://another.example/booking','snippet'=>'Classes at Oak Hall, Exeter EX1 1AA'];
$assert((bh_discovery_identity_match($archive,$alternate)['id']??null)===8,'Archived identity matches a different URL with exact specific name and full postcode');
$assert(bh_discovery_identity_match($archive,['title'=>'Unknown result','website'=>'http://www.directory.example/groups/old/?fbclid=x'])!==null,'Scheme, www and tracking variants of an archived URL are equivalent');
$assert(bh_discovery_identity_match($archive,['title'=>'Unknown result','website'=>'https://directory.example/groups/old?class=2'])===null,'Distinct meaningful query parameter is not suppressed');
$assert(bh_discovery_identity_match($archive,array_replace($alternate,['title'=>'Willow Acorns Toddler Sensory']))===null,'Different activity for the same organiser and postcode survives');
$assert(bh_discovery_identity_match($archive,array_replace($alternate,['snippet'=>'Classes in Exeter EX2 2BB']))===null,'Different full postcode survives');
$assert(bh_discovery_identity_match($archive,array_replace($alternate,['snippet'=>'Classes in Exeter','region_scope'=>'Exeter']))===null,'Town/search region without specific location cannot auto-suppress');
$assert(bh_discovery_identity_match($archive,array_replace($alternate,['snippet'=>'Classes at EX1 1AA or EX2 2BB']))===null,'Conflicting postcodes cannot auto-suppress');
$assert(count(bh_discovery_identity_warnings($archive,array_replace($alternate,['snippet'=>'Classes in Exeter'])))===1,'Name-only archive match remains a review warning');
$assert(bh_discovery_identity_match($archive,array_replace($alternate,['snippet'=>'','verification'=>['schema_names'=>['Willow Acorns'],'schema_locations'=>['EX1 1AA']]]))===null,'Generic organisation structured address is not activity proof');
$bare=bh_discovery_identity_index();
bh_discovery_identity_add($bare,['title'=>'Baby sensory classes','snippet'=>'EX1 1AA','website'=>'https://first.example/'],['kind'=>'archive','id'=>9,'title'=>'Baby sensory classes','source_url'=>'https://first.example/']);
$assert(bh_discovery_identity_match($bare,['title'=>'Baby sensory classes','snippet'=>'EX1 1AA','website'=>'https://second.example/'])===null,'Generic class names never exclude unrelated groups');

$eventHtml='<html><head><title>Willow Acorns Baby Sensory | Book a class</title><script type="application/ld+json">[{"@type":"Organization","name":"Willow Acorns","address":{"postalCode":"EX2 2BB"}},{"@type":"EducationEvent","name":"Willow Acorns Baby Sensory","location":{"@type":"Place","name":"Oak Hall","address":{"addressLocality":"Exeter","postalCode":"EX1 1AA"}}}]</script></head><body>Class details</body></html>';
$eventEvidence=bh_discovery_extract_page_evidence($eventHtml);
$assert(count($eventEvidence['schema_activities']??[])===1&&$eventEvidence['schema_activities'][0]['postcode']==='EX1 1AA','Event-specific structured location is extracted separately from organiser');
$typed=['title'=>'Willow Acorns Baby Sensory | Book a class','website'=>'https://organiser.example/new','verification'=>$eventEvidence];
$assert(bh_discovery_identity_match($archive,$typed)!==null,'Specific structured activity and location match a different page title');
$typed['verification']['schema_activities'][]=['name'=>'Different Event','postcode'=>'EX2 2BB'];
$assert(bh_discovery_identity_match($archive,$typed)===null,'Multi-event page does not silently exclude one activity');
$venueOnly=['title'=>'Willow Acorns Baby Sensory','website'=>'https://new.example/','verification'=>['schema_activities'=>[['name'=>'Willow Acorns Baby Sensory','venue_name'=>'Oak Hall','town'=>'Exeter','postcode'=>'']]]];
$assert(bh_discovery_identity_match($archive,$venueOnly)!==null,'Exact venue and town match without a postcode');
$venueOnly['verification']['schema_activities'][0]['postcode']='EX2 2BB';
$assert(bh_discovery_identity_match($archive,$venueOnly)===null,'Matching venue/town does not override a different explicit postcode');

$directory=bh_discovery_identity_index();
bh_discovery_identity_add($directory,['title'=>'Willow Acorns Baby Sensory','postcode'=>'EX1 1AA','website'=>'https://shared.example/classes'],['kind'=>'directory','id'=>12,'title'=>'Willow Acorns Baby Sensory','source_url'=>'https://shared.example/classes']);
$assert((bh_discovery_identity_match($directory,$alternate,null,true)['id']??null)===12,'Existing directory identity is found across URLs');
$newGroup=['title'=>'Willow Acorns Toddler Sensory','website'=>'https://shared.example/classes','postcode'=>'EX1 1AA'];
$assert(bh_discovery_identity_match($directory,$newGroup,null,true)===null&&count(bh_discovery_identity_warnings($directory,$newGroup))===1,'A shared directory URL does not suppress a different activity');
$assert(bh_discovery_archive_identity_input(['title'=>'Willow Acorns','venue_postcode'=>'EX1 1AA'])['venue_postcode']==='EX1 1AA','Explicit archive identity is validated');
try{bh_discovery_archive_identity_input(['venue_postcode'=>'EXETER']);$assert(false,'Invalid archive postcode rejected');}catch(InvalidArgumentException $e){$assert(true,'Invalid archive postcode rejected');}

echo "Discovery helper tests passed ({$tests} assertions).\n";
