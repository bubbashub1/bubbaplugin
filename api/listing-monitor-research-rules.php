<?php
declare(strict_types=1);

require_once __DIR__ . '/listing-monitor-content-rules.php';

/**
 * Extract a candidate only from an already-fetched source page.
 * Search-result snippets are deliberately not accepted as field evidence.
 */
function bh_lmr_extract_page_candidate(string $field,string $pageUrl,string $html): ?array {
    $page=bh_lmc_extract_page_fields($html,$pageUrl);
    $value=$field==='website'?$pageUrl:($page['fields'][$field]??null);
    if(!is_string($value)||trim($value)==='')return null;
    $evidence=(string)($page['evidence'][$field]??($field==='website'?'Fetched page URL; confirm that this is the organisation’s own website.':''));
    if($evidence==='')return null;
    return [
        'value'=>trim($value),
        'evidence'=>$evidence,
        'page_title'=>(string)($page['page_title']??''),
        'content_text'=>(string)($page['content_text']??'')
    ];
}

/** Require the fetched page itself to match the activity name and, when known, locality. */
function bh_lmr_matches_activity_identity(string $activityTitle,string $location,string $pageTitle,string $pageText,string $pageUrl,string $searchResultTitle=''): bool {
    $words=preg_split('/[^a-z0-9]+/i',strtolower($activityTitle),-1,PREG_SPLIT_NO_EMPTY)?:[];
    $words=array_values(array_unique(array_filter($words,static fn($word)=>strlen($word)>=3)));
    if(!$words)return false;
    $haystack=strtolower($pageTitle.' '.$pageText.' '.$pageUrl.' '.$searchResultTitle);
    $matches=count(array_filter($words,static fn($word)=>str_contains($haystack,$word)));
    if($matches<min(2,count($words)))return false;
    $location=trim($location);
    if($location!==''&&!str_contains($haystack,strtolower($location)))return false;
    return true;
}
