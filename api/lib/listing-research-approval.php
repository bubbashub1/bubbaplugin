<?php
declare(strict_types=1);
require_once __DIR__.'/listing-checker-cycle.php';

/** Only scalar activity columns with known meanings may be written by explicit admin approval.
 * Session, organiser and venue changes require their own reviewed workflow.
 */
function bh_listing_approval_fields(): array {
    return [
        'description'=>1200, 'category'=>120, 'age_range'=>255, 'price_from'=>10,
        'website'=>500, 'booking_url'=>500, 'facebook_url'=>500, 'instagram_url'=>500,
        'contact_email'=>254, 'contact_phone'=>50, 'town'=>120, 'postcode'=>20
    ];
}

function bh_listing_approval_value(string $field, $raw): string {
    $allowed = bh_listing_approval_fields();
    if (!isset($allowed[$field]) || !is_string($raw)) throw new InvalidArgumentException('Field is not supported for automatic application.');
    $value = trim($raw);
    if ($value === '' || strlen($value) > $allowed[$field] || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value)) throw new InvalidArgumentException('Suggested value is empty, too long or contains invalid characters.');
    if (in_array($field,['website','booking_url','facebook_url','instagram_url'],true)) {
        $parts = parse_url($value);
        if (!is_array($parts) || strtolower((string)($parts['scheme']??'')) !== 'https' || isset($parts['user']) || isset($parts['pass']) || !filter_var($value,FILTER_VALIDATE_URL)) throw new InvalidArgumentException('A valid HTTPS link is required.');
    }
    if ($field === 'contact_email' && !filter_var($value,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid contact email.');
    if ($field === 'price_from' && !preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$value)) throw new InvalidArgumentException('Invalid GBP price.');
    if ($field === 'contact_phone' && !preg_match('/^(?:\+44|0044|0)[\d ().-]{8,19}$/D',$value)) throw new InvalidArgumentException('Invalid telephone number.');
    if ($field === 'postcode' && !preg_match('/^(?:GIR 0AA|[A-Z]{1,2}[0-9][A-Z0-9]?\s*[0-9][A-Z]{2})$/iD',$value)) throw new InvalidArgumentException('Invalid UK postcode.');
    return $value;
}

/** No silent overwrite: if the field has since been filled, return the whole request for review. */
function bh_listing_approval_plan(array $activity, array $suggestions, array $selected): array {
    if (!$selected || count($selected)>count(bh_listing_approval_fields())) throw new InvalidArgumentException('Select one or more supported suggestions.');
    $updates=[];
    foreach ($selected as $field) {
        if (!is_string($field)||isset($updates[$field])||!array_key_exists($field,$activity)||!isset($suggestions[$field])||!is_array($suggestions[$field])) throw new InvalidArgumentException('Selected suggestion is not available on this listing.');
        if ($field==='price_from' && bh_listing_price_missing($activity)===false) throw new DomainException('A price or explicit free status already exists; do not apply a missing-price suggestion.');
        if (trim((string)($activity[$field]??''))!=='' || ($field==='description' && trim((string)($activity['short_description']??''))!=='')) throw new DomainException('A selected field already has a value. Refresh and check the listing before applying.');
        $updates[$field]=bh_listing_approval_value($field,$suggestions[$field]['value']??null);
    }
    return $updates;
}
