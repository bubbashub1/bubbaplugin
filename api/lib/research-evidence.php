<?php
declare(strict_types=1);

require_once __DIR__.'/discovery.php';

/** Research evidence helpers. These functions classify evidence; they never write listing data. */

/** Resolve known Bing wrappers without fetching them; the caller must still use the safe HTTPS fetcher. */
function bh_research_search_result_url(string $raw): ?string
{
    $url = bh_discovery_unwrap_search_url(trim($raw));
    if ($url === null || strtolower((string)parse_url($url, PHP_URL_SCHEME)) !== 'https') return null;
    $host = strtolower(rtrim((string)parse_url($url, PHP_URL_HOST), '.'));
    if ($host === 'bing.com' || str_ends_with($host, '.bing.com')) return null;
    return $url;
}

/** Reserve at least one request for source verification rather than spending the entire budget on search. */
function bh_research_can_search(int $requests, int $limit): bool
{
    return $limit - $requests >= 2;
}

/** Only a completed search with per-listing evidence can suppress another attempt. */
function bh_research_attempt_complete(int $queriesCompleted, int $queriesPlanned, int $eligiblePages, int $pagesFetched, int $pagesMatched): bool
{
    return $queriesPlanned > 0 && $queriesCompleted === $queriesPlanned
        && $pagesFetched === $eligiblePages
        && ($eligiblePages === 0 || $pagesMatched > 0);
}

function bh_research_identity_tokens(array $row): array
{
    $labels = [(string)($row['title'] ?? ''), (string)($row['organiser_organisation_name'] ?? '')];
    $stop = ['the','and','for','with','activity','activities','class','classes','group','groups','club','clubs','baby','babies','toddler','toddlers','children','childrens','school','schools'];
    $tokens = [];
    foreach ($labels as $label) {
        preg_match_all('/[\\p{L}\\p{N}]{3,}/u', strtolower($label), $matches);
        foreach ($matches[0] ?? [] as $token) {
            if (!in_array($token, $stop, true)) $tokens[$token] = true;
        }
    }
    return array_keys($tokens);
}

/** A page needs a meaningful overlap with the activity/organiser name, not just a generic word. */
function bh_research_page_matches_identity(string $pageTitle, string $meta, array $tokens): bool
{
    $distinctive = array_values(array_filter($tokens, static fn(string $token): bool => strlen($token) >= 4));
    if (!$distinctive) return false;
    $haystack = strtolower($pageTitle . ' ' . $meta);
    $matched = 0;
    foreach ($distinctive as $token) {
        if (preg_match('/(?<![\\p{L}\\p{N}])' . preg_quote($token, '/') . '(?![\\p{L}\\p{N}])/u', $haystack)) $matched++;
    }
    $required = count($distinctive) === 1 ? 1 : max(2, (int)ceil(count($distinctive) * 0.6));
    return $matched >= $required;
}

/** True only when a distinctive activity/organiser token appears in the registrable-looking host labels. */
function bh_research_host_matches_identity(string $host, array $tokens): bool
{
    $host = strtolower(trim($host, ". "));
    $labels = explode('.', $host);
    $labels = array_values(array_diff($labels, ['www','co','org','com','net','uk','ac','gov','online','site']));
    // Match complete hostname words only. Substring matching can wrongly treat
    // an unrelated domain (for example "corn" inside "acorns") as the organiser.
    $hostWords = [];
    foreach ($labels as $label) {
        foreach (preg_split('/[^a-z0-9]+/', $label, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $hostWords[$word] = true;
        }
    }
    $distinctive = array_values(array_filter($tokens, static fn(string $token): bool => strlen($token) >= 4));
    foreach ($distinctive as $token) {
        if (isset($hostWords[$token])) return true;
    }
    return false;
}

/** Avoid assigning confidence to a suggestion based solely on a generic search-result match. */
function bh_research_evidence_confidence(string $field, bool $hostMatchesIdentity): int
{
    if ($field === 'website') return $hostMatchesIdentity ? 90 : 0;
    if (in_array($field, ['contact_email','contact_phone','facebook_url','instagram_url','booking_url'], true)) return $hostMatchesIdentity ? 85 : 70;
    if ($field === 'description') return $hostMatchesIdentity ? 80 : 65;
    if ($field === 'age_range') return $hostMatchesIdentity ? 80 : 60;
    return $hostMatchesIdentity ? 75 : 55;
}


/**
 * Build a small set of distinct research searches. The platform name is excluded;
 * query variants focus separately on the activity and the organiser.
 */
function bh_research_build_queries(array $row): array
{
    $clean = static function (array $parts): string {
        $parts = array_filter(array_map(static fn($value): string => trim((string)$value), $parts));
        $query = implode(' ', $parts);
        $query = preg_replace('/\\bBubba\\s*Hub\\b/i', '', $query) ?? $query;
        return trim(preg_replace('/\\s+/', ' ', $query) ?? $query);
    };

    $title = trim((string)($row['title'] ?? ''));
    $organiser = trim((string)($row['organiser_organisation_name'] ?? ''));
    $town = trim((string)($row['town'] ?? ''));
    $region = trim((string)($row['region'] ?? ''));
    $category = trim((string)($row['category'] ?? ''));

    $queries = [];
    if ($title !== '') {
        $queries[] = $clean(['"' . $title . '"', $organiser, $town, $region]);
        if ($organiser !== '') $queries[] = $clean(['"' . $organiser . '"', $town, $category, 'official website contact booking']);
    }
    $unique = [];
    foreach ($queries as $query) {
        if ($query !== '' && !isset($unique[strtolower($query)])) {
            $unique[strtolower($query)] = $query;
        }
    }
    return array_slice(array_values($unique), 0, 2);
}

/**
 * Extract readable page evidence while excluding navigation, scripts and
 * decorative elements that commonly contain irrelevant or injected text.
 */
function bh_research_extract_page_evidence(string $html): array
{
    if (!class_exists('DOMDocument')) {
        return ['title'=>'', 'description'=>'', 'text'=>''];
    }

    $dom = new DOMDocument();
    @$dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);
    $title = trim((string)($xpath->query('//title')?->item(0)?->textContent ?? ''));
    $description = '';
    foreach (["//meta[@name='description']/@content", "//meta[@property='og:description']/@content"] as $path) {
        $node = $xpath->query($path)?->item(0);
        if ($node) {
            $description = trim((string)$node->nodeValue);
            if ($description !== '') break;
        }
    }

    foreach ($xpath->query('//script|//style|//noscript|//svg|//nav|//footer|//header|//aside|//form') ?: [] as $node) {
        if ($node->parentNode) $node->parentNode->removeChild($node);
    }
    $body = $xpath->query('//body')?->item(0);
    $text = $body ? (string)$body->textContent : (string)$dom->textContent;
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\\s+/u', ' ', $text) ?? $text;

    return [
        'title' => substr($title, 0, 250),
        'description' => substr($description, 0, 1000),
        'text' => substr(trim($text), 0, 12000),
    ];
}


/** Resolve only ordinary HTTPS links; reject credentials, fragments and unusual ports. */
function bh_research_normalise_https_link(string $href, string $baseUrl = ''): string
{
    $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($href === '' || preg_match('/^(?:javascript|data|mailto|tel):/i', $href)) return '';
    if (str_starts_with($href, '//')) {
        $href = 'https:' . $href;
    } elseif (str_starts_with($href, '/')) {
        $base = parse_url($baseUrl);
        if (strtolower((string)($base['scheme'] ?? '')) !== 'https' || empty($base['host'])) return '';
        $href = 'https://' . $base['host'] . $href;
    } elseif (!preg_match('/^https:\\/\\//i', $href)) {
        return '';
    }

    $parts = parse_url($href);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) return '';
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return '';
    if (isset($parts['port']) && (int)$parts['port'] !== 443) return '';
    $host = strtolower(rtrim((string)$parts['host'], '.'));
    if (!preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $host) || str_contains($host, '..')) return '';
    return $href;
}
