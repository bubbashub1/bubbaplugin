<?php
declare(strict_types=1);

/**
 * Pure helpers for Discovery search planning and result normalisation.
 * These functions do not access the database or make network requests.
 */
function bh_discovery_build_queries(string $term, string $scope): array
{
    $term = trim(preg_replace('/\\s+/u', ' ', $term) ?? $term);
    $scope = trim(preg_replace('/\\s+/u', ' ', $scope) ?? $scope);
    if ($term === '' || $scope === '') {
        return [];
    }

    $queries = [
        $term . ' (' . $scope . ') family baby toddler activity class',
        '"' . str_replace('"', '', $term) . '" (' . $scope . ') parents children groups sessions',
        $term . ' (' . $scope . ') timetable booking venue organiser',
    ];

    $unique = [];
    foreach ($queries as $query) {
        $query = trim(preg_replace('/\\s+/u', ' ', $query) ?? $query);
        if ($query !== '') {
            $unique[strtolower($query)] = $query;
        }
    }
    return array_values($unique);
}

function bh_discovery_request_budgets(int $requestLimit): array
{
    $limit = max(1, min(200, $requestLimit));
    $search = max(1, (int)floor($limit * 0.7));
    return ['search' => $search, 'verification' => $limit - $search, 'total' => $limit];
}

function bh_discovery_rotate_queries(array $queries, int $offset): array
{
    $count = count($queries);
    if ($count < 2) {
        return $queries;
    }
    $offset = (($offset % $count) + $count) % $count;
    return array_slice($queries, $offset, null, true) + array_slice($queries, 0, $offset, true);
}

function bh_discovery_canonicalize_url(string $url): ?string
{
    try {
        $parts = parse_url(trim($url));
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($parts)
        || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])) {
        return null;
    }

    $scheme = strtolower((string)$parts['scheme']);
    $host = strtolower(rtrim((string)$parts['host'], '.'));
    if (!preg_match('/^[a-z0-9.-]+$/', $host)
        || str_contains($host, '..')
        || str_starts_with($host, '.')
        || str_ends_with($host, '.')) {
        return null;
    }

    $port = isset($parts['port']) ? (int)$parts['port'] : null;
    if ($port !== null && ($port < 1 || $port > 65535)) {
        return null;
    }
    if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
        $port = null;
    }

    $path = (string)($parts['path'] ?? '');
    if ($path === '') {
        $path = '/';
    } elseif ($path !== '/') {
        $path = rtrim($path, '/');
    }

    $query = (string)($parts['query'] ?? '');
    if ($query !== '') {
        $pairs = explode('&', $query);
        $pairs = array_values(array_filter($pairs, static function (string $pair): bool {
            $key = strtolower(rawurldecode(explode('=', $pair, 2)[0]));
            return !preg_match('/^(utm_[a-z0-9_]+|fbclid|gclid|msclkid|dclid|mc_cid|mc_eid)$/', $key);
        }));
        $keys = array_map(static function (string $pair): string {
            return strtolower(rawurldecode(explode('=', $pair, 2)[0]));
        }, $pairs);
        // Preserve ordering when a parameter is repeated; some endpoints use
        // repeated-key order as meaningful input.
        if (count($keys) === count(array_unique($keys))) {
            sort($pairs, SORT_STRING);
        }
        $query = implode('&', $pairs);
    }

    return $scheme . '://' . $host . ($port !== null ? ':' . $port : '')
        . $path . ($query !== '' ? '?' . $query : '');
}

/**
 * Unwrap Bing's a1 base64 redirect form when present. Non-Bing result URLs
 * are returned unchanged after strict URL validation.
 */
function bh_discovery_unwrap_search_url(string $url): ?string
{
    try {
        $parts = parse_url(trim($url));
    } catch (Throwable $e) {
        return null;
    }
    if (!is_array($parts) || empty($parts['host'])) {
        return null;
    }

    $host = strtolower(rtrim((string)$parts['host'], '.'));
    if ($host === 'bing.com' || str_ends_with($host, '.bing.com')) {
        parse_str((string)($parts['query'] ?? ''), $query);
        $encoded = (string)($query['u'] ?? '');
        if (!str_starts_with($encoded, 'a1')) {
            return null;
        }
        $decoded = base64_decode(strtr(substr($encoded, 2), '-_', '+/'), true);
        if (!is_string($decoded) || bh_discovery_canonicalize_url($decoded) === null) {
            return null;
        }
        return $decoded;
    }

    return bh_discovery_canonicalize_url($url) !== null ? $url : null;
}


/**
 * Extract a conservative organiser identity from a Discovery candidate.
 * Prefer Schema.org names; fall back to the fetched page title, then result title.
 */
function bh_discovery_text_name_tokens(string $name): array
{
    $name = strtolower(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    preg_match_all('/[a-z0-9]{3,}/', $name, $matches);
    $generic = [
        'activity','activities','baby','babies','toddler','toddlers','children','child',
        'class','classes','group','groups','session','sessions','club','clubs',
        'centre','center','school','workshop','workshops','family','families',
        'ltd','limited','llp','cic','company','community','official','website',
        'booking','timetable','welcome','home','the','and','for',
    ];
    $tokens = array_values(array_unique(array_filter($matches[0] ?? [], static function (string $token) use ($generic): bool {
        return !in_array($token, $generic, true);
    })));
    sort($tokens);
    return $tokens;
}

/**
 * Keep distinct Schema.org names separate: JSON-LD may describe both an event
 * and its organiser, and combining those names would create false matches.
 */
function bh_discovery_candidate_name_token_sets(array $candidate): array
{
    $verification = is_array($candidate['verification'] ?? null) ? $candidate['verification'] : [];
    $names = is_array($verification['schema_names'] ?? null) ? $verification['schema_names'] : [];
    $names[] = (string)($verification['page_title'] ?? '');
    $names[] = (string)($candidate['title'] ?? '');

    $sets = [];
    foreach ($names as $name) {
        if (!is_string($name) || trim($name) === '') {
            continue;
        }
        $tokens = bh_discovery_text_name_tokens($name);
        if (count($tokens) < 2) {
            continue;
        }
        $key = implode('|', $tokens);
        $sets[$key] = $tokens;
    }
    return array_slice(array_values($sets), 0, 7);
}

/** Return a normalised hostname without the conventional www prefix. */
function bh_discovery_candidate_host(array $candidate): string
{
    $url = (string)($candidate['canonical_website'] ?? $candidate['website'] ?? '');
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $host = rtrim($host, '.');
    return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
}

/** Location tokens are only taken from extracted structured page locations. */
function bh_discovery_candidate_location_tokens(array $candidate): array
{
    $verification = is_array($candidate['verification'] ?? null) ? $candidate['verification'] : [];
    $locations = is_array($verification['schema_locations'] ?? null) ? $verification['schema_locations'] : [];
    $tokens = [];
    foreach ($locations as $location) {
        if (!is_string($location)) {
            continue;
        }
        preg_match_all('/[a-z0-9]{3,}/i', strtolower($location), $matches);
        foreach ($matches[0] ?? [] as $token) {
            if (!in_array($token, ['county','region','united','kingdom'], true)) {
                $tokens[$token] = true;
            }
        }
    }
    return array_keys($tokens);
}

/**
 * Compare two candidates without discarding either.
 * Cross-domain matches require a strong name match and corroborating structured location.
 */
function bh_discovery_compare_candidates(array $candidate, array $existing): ?array
{
    $newNameSets = bh_discovery_candidate_name_token_sets($candidate);
    $oldNameSets = bh_discovery_candidate_name_token_sets($existing);
    if (!$newNameSets || !$oldNameSets) {
        return null;
    }

    $similarity = 0.0;
    $sharedNameTokens = 0;
    foreach ($newNameSets as $newNames) {
        foreach ($oldNameSets as $oldNames) {
            $intersection = array_values(array_intersect($newNames, $oldNames));
            $union = array_values(array_unique(array_merge($newNames, $oldNames)));
            $score = count($union) > 0 ? count($intersection) / count($union) : 0.0;
            if ($score > $similarity) {
                $similarity = $score;
                $sharedNameTokens = count($intersection);
            }
        }
    }
    if ($similarity < 0.8 || $sharedNameTokens < 2) {
        return null;
    }

    $newLocations = bh_discovery_candidate_location_tokens($candidate);
    $oldLocations = bh_discovery_candidate_location_tokens($existing);
    $locationMatch = (bool)array_intersect($newLocations, $oldLocations);
    $locationConflict = $newLocations && $oldLocations && !$locationMatch;
    if ($locationConflict) {
        return null;
    }

    $newHost = bh_discovery_candidate_host($candidate);
    $oldHost = bh_discovery_candidate_host($existing);
    if ($newHost !== '' && $newHost === $oldHost) {
        return [
            'match_type' => 'same_website',
            'reason' => 'The same website has a closely matching organiser name.',
            'similarity' => round($similarity, 2),
        ];
    }
    if ($newHost !== '' && $oldHost !== '' && $locationMatch) {
        return [
            'match_type' => 'same_name_and_location',
            'reason' => 'A closely matching organiser name and structured location appear on different websites.',
            'similarity' => round($similarity, 2),
        ];
    }
    return null;
}
