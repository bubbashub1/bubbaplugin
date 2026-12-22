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
- Use search-result titles and snippets only to locate candidate pages; they are never field evidence.
- Fetch a maximum of five relevant candidate pages per activity through the shared hardened HTTP helper. Revalidate every redirect and DNS result, and reject private/reserved addresses, unsupported ports, oversized responses and failed TLS checks.
- Require the fetched page title and page text themselves to match the activity name and, when known, its locality. A matching search-result title or snippet cannot satisfy this identity check.
- Extract the proposed field value and evidence excerpt from the fetched page itself. If the page is inaccessible, identity is uncertain, or the requested field is not explicitly present, do not create a proposed value.
- Record the exact query, provider, search-result title, fetched page title and URL, extracted value, field-specific evidence excerpt, observation time and confidence/reason.
- A page-name/locality match does not prove that the page is organisation-controlled. The review screen must say this clearly and require the administrator to confirm ownership before approval.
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
- Search-result title and fetched page title.
- Fetched source URL and the exact field-specific evidence excerpt.
- When the source was checked.
- The name/locality match and confidence reason.
- A clear warning that page identity matching does not prove organisation ownership; the administrator must confirm that the source is controlled by the organisation before approval.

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
2. A search result for a similarly named organisation in another town is rejected because the fetched page itself fails the locality match.
3. A search snippet containing a phone number, email or timetable does not create a proposed value when the fetched page does not contain that value.
4. A populated field is not replaced by a search result.
5. No result and unavailable search provider are distinct outcomes; neither creates a made-up value.
6. An official page changing its telephone or social link creates a before/after finding with source evidence.
7. A first successful website snapshot can suggest a missing telephone, description or structured opening time, but does not overwrite any populated field.
8. Unrelated page changes do not create field-change alerts.
9. Ambiguous timetable text does not become a proposed time.
10. Timeouts, redirects to private/reserved addresses, TLS failures and oversized responses are blocked or classified as unable to verify.
11. Repeated identical evidence is deduplicated without losing history.
12. Draft approval updates only explicitly approved fields and rejects a stale snapshot.
13. No worker changes `bh_activities` or publishes/unpublishes a listing.
14. Tests run against disposable fixtures/MySQL only; staging workers remain disabled until the administrator explicitly starts acceptance testing.

## Delivery order

1. Add schema and pure extraction/matching tests.
2. Add the listing-specific research worker for supported contact/link fields.
3. Connect its findings to the existing review interface and verify evidence rendering.
4. Add official-site snapshot storage and content comparison for the same supported fields.
5. Extend carefully to description and timetable fields only after fixture coverage demonstrates reliable extraction.
6. Run PHP lint, offline security/extraction tests, disposable MySQL integration and admin API tests.
7. Deploy to staging only after the code review and CI gates pass; leave all new workers disabled.
