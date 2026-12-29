<?php
declare(strict_types=1);

/**
 * Deterministic evidence extraction and relevance scoring for Discovery.
 * This is a triage aid, not proof that an organiser or activity is genuine.
 */

function bh_discovery_tokens(string $text): array
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $parts = preg_split('/[^\\p{L}\\p{N}]+/u', strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
    if (!is_array($parts)) return [];
    $stop = [
        'the','and','for','with','from','into','your','our','you','are','was','were',
        'activity','activities','class','classes','group','groups','session','sessions',
        'under','over','years','year','old','of','in','at','to',
        'a','an','on','by','or','near','all','uk','online','book','booking'
    ];
    $tokens = [];
    foreach ($parts as $part) {
        if (strlen($part) < 3 || in_array($part, $stop, true)) continue;
        $tokens[$part] = true;
    }
    return array_keys($tokens);
}

/** @return array<string,mixed> */
function bh_discovery_extract_page_evidence(string $html): array
{
    if ($html === '' || strlen($html) > 524288 || !class_exists('DOMDocument')) return [];
    $previous = libxml_use_internal_errors(true);
    try {
        $dom = new DOMDocument('1.0', 'UTF-8');
        if (!@$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return [];
        $xpath = new DOMXPath($dom);
        $first = static function (string $query) use ($xpath): string {
            $node = $xpath->query($query)?->item(0);
            return $node ? trim((string)($node->nodeValue ?? $node->textContent ?? '')) : '';
        };
        $pageTitle = $first('//title');
        $ogTitle = $first("//meta[translate(@property,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='og:title']/@content");
        $description = $first("//meta[translate(@name,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='description']/@content");
        if ($description === '') {
            $description = $first("//meta[translate(@property,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='og:description']/@content");
        }

        $bodyChunks = [];
        foreach ($xpath->query('//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::noscript) and not(ancestor::svg) and not(ancestor::nav) and not(ancestor::footer)]') ?: [] as $textNode) {
            $chunk = trim((string)$textNode->nodeValue);
            if ($chunk !== '') $bodyChunks[] = $chunk;
        }
        $bodyText = html_entity_decode(implode(' ', $bodyChunks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $bodyText = trim(preg_replace('/\\s+/u', ' ', $bodyText) ?? $bodyText);

        $schemaTypes = [];
        $schemaNames = [];
        $schemaDescriptions = [];
        $schemaLocations = [];
        $schemaActivities = [];
        foreach ($xpath->query("//script[translate(@type,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='application/ld+json']") ?: [] as $script) {
            $raw = trim((string)$script->textContent);
            if ($raw === '' || strlen($raw) > 100000) continue;
            $decoded = json_decode($raw, true, 24);
            if (!is_array($decoded)) continue;
            $nodes = [$decoded];
            while ($nodes) {
                $item = array_pop($nodes);
                if (!is_array($item)) continue;
                if (array_is_list($item)) { $nodes = array_merge($nodes, $item); continue; }
                $eventType = false;
                if (isset($item['@type'])) {
                    foreach ((array)$item['@type'] as $type) {
                        if (is_string($type)) { $type = preg_replace('#^.*/#', '', trim($type)) ?? trim($type); if (preg_match('/^[A-Za-z][A-Za-z0-9]{0,60}$/', $type)) { $schemaTypes[$type] = true; if(str_ends_with($type,'Event')||in_array($type,['Course','CourseInstance'],true))$eventType=true; } }
                    }
                }
                if (isset($item['name']) && is_string($item['name'])) {
                    $value = trim($item['name']);
                    if ($value !== '') $schemaNames[$value] = true;
                }
                if (isset($item['description']) && is_string($item['description'])) {
                    $value = trim($item['description']);
                    if ($value !== '') $schemaDescriptions[$value] = true;
                }
                if (isset($item['address'])) {
                    $address = $item['address'];
                    if (is_string($address)) {
                        if (trim($address) !== '') $schemaLocations[trim($address)] = true;
                    } elseif (is_array($address)) {
                        foreach (['streetAddress','addressLocality','addressRegion','postalCode','addressCountry'] as $key) {
                            if (isset($address[$key]) && is_string($address[$key]) && trim($address[$key]) !== '') $schemaLocations[trim($address[$key])] = true;
                        }
                    }
                }
                // Keep the event's own name and location together. Never
                // attach an unrelated organiser address to an activity.
                if($eventType&&is_string($item['name']??null)){
                    $location=is_array($item['location']??null)&&!array_is_list($item['location'])?$item['location']:[];
                    $address=$location['address']??$item['address']??[];
                    $entry=['name'=>trim($item['name']),'venue_name'=>is_string($location['name']??null)?trim($location['name']):'','town'=>is_array($address)&&is_string($address['addressLocality']??null)?trim($address['addressLocality']):'','postcode'=>is_array($address)&&is_string($address['postalCode']??null)?trim($address['postalCode']):(is_string($address)?trim($address):'')];
                    if($entry['name']!=='')$schemaActivities[json_encode($entry,JSON_INVALID_UTF8_SUBSTITUTE)]=$entry;
                }
                foreach (['@graph','itemListElement','subEvent','event','offers'] as $key) {
                    if (isset($item[$key]) && is_array($item[$key])) $nodes = array_merge($nodes, array_is_list($item[$key]) ? $item[$key] : [$item[$key]]);
                }
            }
        }

        $title = $pageTitle !== '' ? $pageTitle : $ogTitle;
        $schemaNames = array_slice(array_keys($schemaNames), 0, 5);
        $schemaDescriptions = array_slice(array_keys($schemaDescriptions), 0, 5);
        $schemaLocations = array_slice(array_keys($schemaLocations), 0, 10);
        return [
            'page_title' => substr($title, 0, 250),
            'description' => substr($description, 0, 500),
            'text_excerpt' => substr($bodyText, 0, 1800),
            'schema_types' => array_slice(array_keys($schemaTypes), 0, 12),
            'schema_names' => $schemaNames,
            'schema_descriptions' => $schemaDescriptions,
            'schema_locations' => $schemaLocations,
            'schema_activities' => array_slice(array_values($schemaActivities),0,5),
        ];
    } catch (Throwable $e) {
        return [];
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/** @return array<string,mixed> */
function bh_discovery_assess_page_evidence(string $term, array $regions, array $evidence): array
{
    $pageTitle = trim((string)($evidence['page_title'] ?? ''));
    $description = trim((string)($evidence['description'] ?? ''));
    $body = trim((string)($evidence['text_excerpt'] ?? ''));
    $schemaNames = is_array($evidence['schema_names'] ?? null) ? $evidence['schema_names'] : [];
    $schemaDescriptions = is_array($evidence['schema_descriptions'] ?? null) ? $evidence['schema_descriptions'] : [];
    $schemaLocations = is_array($evidence['schema_locations'] ?? null) ? $evidence['schema_locations'] : [];
    $schemaTypes = is_array($evidence['schema_types'] ?? null) ? $evidence['schema_types'] : [];

    $termTokens = bh_discovery_tokens($term);
    $allText = implode(' ', array_merge([$pageTitle, $description, $body], $schemaNames, $schemaDescriptions));
    $allTokens = array_fill_keys(bh_discovery_tokens($allText), true);
    $matchedTerms = array_values(array_filter($termTokens, static fn(string $token): bool => isset($allTokens[$token])));
    $termCoverage = $termTokens ? count($matchedTerms) / count($termTokens) : 0.0;

    $regionTokens = [];
    foreach ($regions as $region) {
        if (!is_string($region)) continue;
        $region = trim($region);
        if ($region !== '' && strtolower($region) !== 'all') {
            foreach (bh_discovery_tokens($region) as $token) $regionTokens[$token] = true;
        }
    }
    $locationText = implode(' ', array_merge($schemaLocations, [$body, $description]));
    $locationWords = array_fill_keys(bh_discovery_tokens($locationText), true);
    $matchedRegions = array_values(array_filter(array_keys($regionTokens), static fn(string $token): bool => isset($locationWords[$token])));
    $regionRequired = count($regionTokens) > 0;
    $regionMatched = !$regionRequired || count($matchedRegions) > 0;

    $types = array_map('strtolower', $schemaTypes);
    $hasBusinessSchema = (bool)array_intersect($types, ['localbusiness','organization','person','event','sportsactivitylocation','childcare']);
    $hasUsefulContent = $pageTitle !== '' || $description !== '' || $body !== '';
    $score = (int)round($termCoverage * 60);
    if ($pageTitle !== '' && array_intersect(bh_discovery_tokens($pageTitle), $termTokens)) $score += 15;
    if ($description !== '' && array_intersect(bh_discovery_tokens($description), $termTokens)) $score += 10;
    if ($hasBusinessSchema) $score += 10;
    if ($regionRequired && $matchedRegions) $score += 15;
    if (!$regionRequired) $score += 5;
    $score = min(100, $score);

    if (!$hasUsefulContent) {
        $level = 'weak';
    } elseif ($termCoverage >= 0.6 && $regionMatched && ($pageTitle !== '' || $hasBusinessSchema)) {
        $level = 'strong';
    } elseif ($termCoverage >= 0.3 || ($hasBusinessSchema && $regionMatched)) {
        $level = 'possible';
    } else {
        $level = 'weak';
    }

    return [
        'relevance_score' => $score,
        'relevance_level' => $level,
        'matched_term_tokens' => $matchedTerms,
        'matched_region_tokens' => $matchedRegions,
        'region_match_required' => $regionRequired,
        'region_match_found' => $regionMatched,
        'schema_types' => array_slice($schemaTypes, 0, 12),
        'assessment_note' => 'Automated page-text signals only. This does not confirm that the activity is current, that sessions are available, or that the page belongs to the organiser.',
    ];
}
