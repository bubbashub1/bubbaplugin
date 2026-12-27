<?php
declare(strict_types=1);

/** Research evidence helpers. These functions classify evidence; they never write listing data. */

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
