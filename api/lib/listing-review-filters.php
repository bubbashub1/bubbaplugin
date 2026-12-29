<?php
declare(strict_types=1);

/** One queue with bounded, server-defined categories. Snapshot rows are always private. */
function bh_listing_review_kind(string $kind): string {
    return in_array($kind,['all','health','research','changes','discovery','activity'],true)?$kind:'all';
}
function bh_listing_review_kind_where(string $kind): string {
    $sql="f.finding_type<>'source_content_observation'";
    $extra=match(bh_listing_review_kind($kind)){
        'health'=>"f.check_type='health' AND f.finding_type NOT IN('source_content_change','activity_running_status','source_availability_warning')",
        'research'=>"(f.check_type='research' OR f.finding_type='manual_research_source')",
        'changes'=>"f.finding_type='source_content_change'",
        'discovery'=>"f.check_type='discovery' AND f.finding_type<>'manual_research_source'",
        'activity'=>"f.finding_type IN('activity_running_status','source_availability_warning')",
        default=>''
    };
    return $sql.($extra!==''?' AND '.$extra:'');
}
