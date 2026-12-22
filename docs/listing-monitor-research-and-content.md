# Listing Monitor — web research and content-change bridge

## Purpose

Complete the three agreed Listing Monitor functions for the Activities directory without replacing the existing monitor:

1. Detect missing or incomplete listing fields.
2. Search the public web for evidence that may fill those gaps.
3. Re-check the listing's existing official website for changes to published details.

All results are private review findings. No worker may write to `bh_activities`, publish a listing, remove a listing, or change its status. Only the existing explicit draft-approval action may update approved fields.

## Reuse decisions

Keep the current Listing Monitor dashboard, `bh_listing_check_findings`, `bh_listing_monitor_drafts`, `bh_listing_monitor_website_history`, admin session/CSRF checks, and stale-snapshot approval guard.

Do not reuse the new-listing discovery worker as a substitute for listing-specific research: its current purpose is to find possible new organisations from broad search terms, not research a known activity with a missing field.

Keep website availability/closure checks separate from content comparison. A site returning HTTP 200 is not proof that its published details still match Bubba Hub.

## Workstream A — research missing fields

For an existing activity with a missing field:

- Build a narrow search query from the exact activity name, town/region and the field being researched.
- Search only when a field is genuinely missing; do not overwrite a populated field with a search result.
- Prefer the organisation's own website and business-controlled public profiles. Treat directories, aggregators and search snippets as leads, not authoritative confirmation.
- Record the exact query, provider, result title, source URL, snippet/evidence, field name, extracted candidate value, search time and confidence.
- Never turn a search result into a public update. It must appear as a proposed value in the existing review flow.
- If no usable value is found, record that research was attempted and leave the field blank; do not invent a value.
- Avoid image suggestions in this workstream. Images need separate rights/permission review.

Initial web-search fields should be telephone, email, website, Facebook, Instagram and booking link. The saved-site content workstream also compares meta descriptions and explicit schema.org opening-hours/event-schedule data. Prices, age ranges and unstructured timetable text remain out of scope until stronger extraction rules and fixtures exist.

## Workstream B — official website content comparison

Use the website already saved on the listing as the source of record for this first pass. Do not silently replace the source website with a third-party directory.

- Fetch the existing website using the same hardened URL/redirect/public-IP/TLS/timeout/response-size rules as the current website checker.
- Extract only fields that can be identified with reasonable confidence: page title, meta description, visible telephone/email, official Facebook/Instagram links, booking/timetable links, and clearly labelled opening/session information where present. Structured schema.org opening-hours and event-schedule fields are preferred for timing suggestions; ambiguous free text is not inferred.
- Keep a dated snapshot and content hash so the next check can identify a change rather than merely report the same content repeatedly. The first successful snapshot may also suggest explicit source fields that are missing from the listing; it never replaces populated listing values.
- Compare extracted values with the current listing values. A changed source value becomes a finding with before/after values, source URL and a short evidence excerpt.
- Do not infer a changed price, opening time, session time, age range or closure from ambiguous text.
- A page fetch failure is an availability result, not evidence that its content changed.
- Ignore navigation, cookie banners, rotating banners and unrelated page chrome where practical; do not alert on a content-hash change alone.

## Evidence and review requirements

Every proposed change must show:

- Listing name and field.
- Current value and proposed value.
- Source URL and the exact evidence excerpt.
- When the source was checked.
- Why the source is considered relevant and a confidence label.
- Whether the evidence came from an official source, a public profile, or a third-party search result.

The existing review draft must snapshot the exact live value for every proposed field. Approval must continue to reject stale snapshots. Rejecting or ignoring a finding must never alter the public listing.

## Operational safeguards

- New workers are CLI-only and use database advisory locks.
- Bounded batch size, request count, per-request timeout, overall runtime and response size.
- No user-controlled URL may bypass the current public-IP and redirect validation.
- Store each attempt and distinguish no result, source unavailable, parse failure and usable evidence.
- Deduplicate repeated identical suggestions while retaining dated evidence/history.
- New research/content workers remain disabled and unscheduled until staging acceptance. The admin settings API refuses to enable either worker until its required additive migration is present.
- Do not run the website worker or research worker against production as part of development.

## Acceptance tests

1. A listing missing a telephone number can produce a private, sourced candidate; the listing's live telephone remains unchanged.
2. A search result for a similarly named organisation in another town is rejected or marked low-confidence, not presented as a confident suggestion.
3. A populated field is not replaced by a search result.
4. No result and unavailable search provider are distinct outcomes; neither creates a made-up value.
5. An official page changing its telephone or social link creates a before/after finding with source evidence.
6. A first successful website snapshot can suggest a missing telephone, description or structured opening time, but does not overwrite any populated field.
6. Unrelated page changes do not create field-change alerts.
7. Ambiguous timetable text does not become a proposed time.
8. Timeouts, redirects to private/reserved addresses, TLS failures and oversized responses are blocked or classified as unable to verify.
9. Repeated identical evidence is deduplicated without losing history.
10. Draft approval updates only explicitly approved fields and rejects a stale snapshot.
11. No worker changes `bh_activities` or publishes/unpublishes a listing.
12. Tests run against disposable fixtures/MySQL only; staging workers remain disabled until the administrator explicitly starts acceptance testing.

## Delivery order

1. Add schema and pure extraction/matching tests.
2. Add the listing-specific research worker for supported contact/link fields.
3. Connect its findings to the existing review interface and verify evidence rendering.
4. Add official-site snapshot storage and content comparison for the same supported fields.
5. Extend carefully to description and timetable fields only after fixture coverage demonstrates reliable extraction.
6. Run PHP lint, offline security/extraction tests, disposable MySQL integration and admin API tests.
7. Deploy to staging only after the code review and CI gates pass; leave all new workers disabled.
