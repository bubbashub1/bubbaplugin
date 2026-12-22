<?php
declare(strict_types=1);

/**
 * Offline, side-effect-free extraction rules for Listing Monitor page snapshots.
 * Input is already-fetched HTML. This helper never performs network requests.
 */
function bh_lmc_normalize_text(string $value, int $limit = 1200): string {
    $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = preg_replace('/\\s+/u', ' ', trim($value)) ?? trim($value);
    return mb_substr($value, 0, $limit, 'UTF-8');
}

function bh_lmc_absolute_url(string $href, string $pageUrl): ?string {
    $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($href === '' || preg_match('/^(?:javascript|data|mailto|tel):/i', $href)) return null;
    $base = parse_url($pageUrl);
    if (!is_array($base) || !in_array(strtolower((string)($base['scheme'] ?? '')), ['http','https'], true) || empty($base['host'])) return null;
    if (preg_match('~^https?://~i', $href)) {
        $p = parse_url($href);
        if (!is_array($p) || !in_array(strtolower((string)($p['scheme'] ?? '')), ['http','https'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return null;
        return $href;
    }
    $origin = strtolower((string)$base['scheme']) . '://' . (string)$base['host'];
    if (isset($base['port'])) $origin .= ':' . (int)$base['port'];
    if (str_starts_with($href, '//')) return strtolower((string)$base['scheme']) . ':' . $href;
    if (str_starts_with($href, '#')) return null;
    if (str_starts_with($href, '?')) return $origin . (string)($base['path'] ?? '/') . $href;
    if (str_starts_with($href, '/')) return $origin . $href;
    $path = rtrim(dirname((string)($base['path'] ?? '/')), '/') . '/' . $href;
    $parts = parse_url($path);
    if ($parts === false) return null;
    $segments = [];
    foreach (explode('/', (string)($parts['path'] ?? '/')) as $segment) {
        if ($segment === '' || $segment === '.') continue;
        if ($segment === '..') { array_pop($segments); continue; }
        $segments[] = $segment;
    }
    $resolved = '/' . implode('/', $segments);
    if (str_ends_with((string)($parts['path'] ?? ''), '/') && $resolved !== '/') $resolved .= '/';
    return $origin . $resolved . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

/**
 * Extract only explicit machine-readable/contact links and basic page metadata.
 * Each value includes its evidence; ambiguous free-text guesses are deliberately omitted.
 */
function bh_lmc_extract_page_fields(string $html, string $pageUrl): array {
    $result = ['fields' => [], 'evidence' => [], 'page_title' => '', 'content_text' => ''];
    if ($html === '' || strlen($html) > 1048576) return $result;
    if (!class_exists(DOMDocument::class)) return $result;

    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) return $result;
    $xp = new DOMXPath($dom);

    $title = bh_lmc_normalize_text((string)($xp->evaluate('string(//title[1])') ?: ''), 250);
    if ($title !== '') {
        $result['page_title'] = $title;
        $result['fields']['title'] = $title;
        $result['evidence']['title'] = 'Page title: ' . $title;
    }

    $description = '';
    foreach ($xp->query('//meta[translate(@name,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="description"]/@content | //meta[translate(@property,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="og:description"]/@content') ?: [] as $node) {
        $description = bh_lmc_normalize_text((string)$node->nodeValue, 1200);
        if ($description !== '') break;
    }
    if ($description !== '') {
        $result['fields']['description'] = $description;
        $result['evidence']['description'] = 'Page metadata description: ' . $description;
    }

    $found = ['contact_email' => [], 'phone' => [], 'facebook_url' => [], 'instagram_url' => [], 'booking_url' => []];
    foreach ($xp->query('//a[@href]') ?: [] as $anchor) {
        $href = trim((string)$anchor->getAttribute('href'));
        $label = bh_lmc_normalize_text((string)$anchor->textContent, 180);
        if (stripos($href, 'mailto:') === 0) {
            $email = trim(rawurldecode(explode('?', substr($href, 7), 2)[0]));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) $found['contact_email'][$email] = 'Email link: ' . $email;
            continue;
        }
        if (stripos($href, 'tel:') === 0) {
            $phone = preg_replace('/[^0-9+(). x-]/', '', rawurldecode(substr($href, 4))) ?? '';
            $phone = trim($phone);
            if (strlen(preg_replace('/\\D/', '', $phone) ?? '') >= 7) $found['phone'][$phone] = 'Telephone link: ' . $phone;
            continue;
        }
        $absolute = bh_lmc_absolute_url($href, $pageUrl);
        if ($absolute === null) continue;
        $host = strtolower((string)(parse_url($absolute, PHP_URL_HOST) ?: ''));
        if (preg_match('/(^|\\.)facebook\\.com$/', $host)) $found['facebook_url'][$absolute] = 'Facebook link: ' . $absolute;
        if (preg_match('/(^|\\.)instagram\\.com$/', $host)) $found['instagram_url'][$absolute] = 'Instagram link: ' . $absolute;
        if (str_contains(strtolower((string)parse_url($absolute, PHP_URL_PATH)), 'book') || str_contains(strtolower($label . ' ' . $href), 'timetable') || str_contains(strtolower($label . ' ' . $href), 'schedule') || str_contains(strtolower($label . ' ' . $href), 'reserve') || str_contains(strtolower($label . ' ' . $href), 'classes')) $found['booking_url'][$absolute] = 'Booking/timetable link: ' . ($label !== '' ? $label . ' — ' : '') . $absolute;
    }

    foreach ($found as $field => $values) {
        // More than one distinct value is ambiguous; leave it for human investigation.
        if (count($values) === 1) {
            $result['fields'][$field] = (string)array_key_first($values);
            $result['evidence'][$field] = (string)reset($values);
        }
    }

    $bodyText = bh_lmc_normalize_text((string)($xp->evaluate('string(//body[1])') ?: ''), 6000);
    $result['content_text'] = $bodyText;
    return $result;
}

/** Compare consecutive snapshots; return only explicit, non-empty field changes. */
function bh_lmc_compare_page_fields(array $previous, array $current, array $live, array $evidence = []): array {
    $changes = [];
    $proof = [];
    foreach (['description','phone','contact_email','facebook_url','instagram_url','booking_url'] as $field) {
        $new = trim((string)($current[$field] ?? ''));
        if ($new === '' || !array_key_exists($field, $previous)) continue;
        $old = trim((string)$previous[$field]);
        $normalOld = preg_replace('/\\s+/u', ' ', $old) ?? $old;
        $normalNew = preg_replace('/\\s+/u', ' ', $new) ?? $new;
        if (strcasecmp($normalOld, $normalNew) === 0) continue;
        if (strcasecmp(trim((string)($live[$field] ?? '')), $new) === 0) continue;
        $changes[$field] = $new;
        $proof[$field] = (string)($evidence[$field] ?? 'Value extracted from the saved website.');
    }
    return ['changes' => $changes, 'evidence' => $proof];
}
