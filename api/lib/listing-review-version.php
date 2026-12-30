<?php
declare(strict_types=1);

/** Bind the admin's explicit consent to exactly the evidence and state shown. */
function bh_listing_review_version(array $finding): string {
    return hash('sha256', (string)($finding['review_status']??'')."\0".(string)($finding['candidate_json']??''));
}
function bh_listing_require_review_version(array $finding,mixed $expected): void {
    if(!is_string($expected)||!hash_equals(bh_listing_review_version($finding),$expected)){
        throw new DomainException('This finding changed since it was displayed. Refresh and review the evidence again.');
    }
}
