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
