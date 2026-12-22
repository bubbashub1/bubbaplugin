# Listing Monitor — research and content-change implementation

## Purpose

Complete the three agreed Listing Monitor functions for the Activities directory:

1. Identify missing or incomplete listing fields.
2. Search the public web for credible information that may fill those gaps and save evidence-backed suggestions for administrator review.
3. Revisit each listing's existing official source and detect meaningful changes to fields already stored in Bubba Hub.

This extends the existing Listing Monitor. It does not create a second dashboard, replace the findings table, or alter public listings automatically.

## Non-negotiable safety rules

- Workers are CLI-only and read-only with respect to `bh_activities`.
- A worker may write findings, source observations and private review drafts only.
- No source result is authoritative merely because a search engine returned it.
- Every proposed value must retain the exact source URL, observation time, a short evidence excerpt, the field being proposed and a confidence/reason.
- Search snippets alone may identify a candidate source, but must not be used as sufficient evidence to propose a contact number, opening time, session time or other precise value. Fetch and inspect the source page first.
- Prefer the listing's own website and pages linked from it. For web discovery, prefer official organisation websites and organisation-controlled public profiles. Third-party directories are corroboration only unless no primary source can be found; label them accordingly.
- Never infer a phone number, email, price, timetable, address, closure or social account from a similar organisation.
- Do not download or suggest replacement images in this feature.
- Do not treat access denial, bot protection, timeout, TLS, DNS or server errors as evidence that content has changed or a listing has closed.
- All changes remain private until the administrator explicitly approves them through the existing draft workflow. Preserve its snapshot conflict check.

## Separate the two monitoring jobs

### A. Missing-field research

Use existing completeness findings as the queue of work. For each eligible finding:

1. Load the current activity and its missing-field list.
2. Build a bounded query using the exact organisation name plus town/region and the field sought. Avoid broad queries that can match similarly named groups.
3. Use the existing Bing RSS provider initially; do not add an API key or new paid service in this phase.
4. Treat search results as leads. Validate candidate URLs as public HTTP(S) destinations and fetch pages using the same hardened redirect, DNS/IP, TLS, timeout and response-size protections as the website monitor.
5. Extract only supported values from the fetched page. Initial field support: official website, Facebook/Instagram links, phone, contact email, short description, opening times and session information. Do not guess unsupported values.
6. Match the organisation using name and locality signals. If identity is ambiguous, save a research-needed finding without a proposed value.
7. Store a finding with field name, candidate value, source URL, source type, evidence excerpt, checked time and confidence/reason. A suggestion is reviewable only when the source page itself supports the value.
8. Deduplicate by activity, field and canonical source/value. Refresh an existing open finding rather than flooding the queue.

### B. Existing-source content monitoring

Keep the current website availability/closure worker's purpose intact. Add a content-observation stage after a successful, safe fetch:

1. Capture a normalized observation of supported fields from the existing official website.
2. Compare observations with the current activity values and the previous successful observation.
3. Distinguish:
   - a difference between website and current listing (possible listing update);
   - a change on the website since the last observation (source changed);
   - a field that could not be extracted (unknown, not removed);
   - a temporary or ambiguous timetable statement (manual review).
4. Only create a proposed change when the page contains a clear value and the field mapping is defensible.
5. Save the exact source page URL, excerpt and timestamp. Do not replace existing data with blank values or interpret missing page text as deletion.
6. Keep the existing closure classification and website history intact. Content observations must not resolve, downgrade or overwrite closure findings.

## Evidence record format

Use the existing `bh_listing_check_findings.candidate_json` and `bh_listing_monitor_drafts` structures initially, avoiding a new migration until actual test data proves a separate observation table is necessary.

Each content/research candidate should use a versioned shape:

```json
{
  "schema_version": 1,
  "kind": "missing_field_research | source_content_change",
  "field": "phone",
  "current_value": "",
  "proposed_value": "01234 567890",
  "source_url": "https://official.example/contact",
  "source_type": "official_website",
  "evidence_excerpt": "Contact us on 01234 567890",
  "observed_at": "2026-12-22T12:00:00Z",
  "confidence": 92,
  "confidence_reason": "Organisation name and town match; value appears on the organisation's own contact page.",
  "identity_match": {
    "name_match": true,
    "locality_match": true
  }
}
```

The example is illustrative only. Values must be extracted from fetched source content, never generated from the example.

When the administrator adds a candidate to review, copy the original field value into `original_snapshot`, the proposed field value into `proposed_changes`, and the source URL plus evidence excerpt into the existing draft record. Keep the existing approval transaction and optimistic snapshot check unchanged.

## Initial field support and conservative extraction

| Field | Acceptable evidence | Do not do |
|---|---|---|
| Website/social links | Explicit links on the official site or clearly organisation-controlled profile | Guess profile handles from names |
| Phone/email | Explicit contact text or structured data on a matched official page | Infer from third-party snippets |
| Short description | Explicit about/description text, trimmed without changing meaning | Rewrite marketing copy or invent claims |
| Opening times | Explicit opening-hours data/text | Treat class schedules as opening hours |
| Session information | Explicit current timetable/class schedule with day/time | Infer recurrence or dates from old pages |
| Price/price details | Explicit current price and relevant conditions | Treat old cached prices as current |
| Address/postcode | Explicit contact/location page with matching organisation | Use a similarly named venue |

For timetables and prices, retain qualifiers such as term-time, booking-only, school holidays, age bands and effective dates. If the extractor cannot preserve the qualifier, do not propose the value.

## Operational controls

- Separate settings for missing-field research and content monitoring; both default disabled.
- Reuse the existing monitor batch/runtime limits and named MySQL advisory locks, but do not share the legacy health queue/run scheduler.
- Add per-host request spacing and a maximum number of search queries per activity.
- Keep a bounded response size and extraction length. Do not execute page scripts.
- Do not crawl arbitrary links. Follow only a small number of relevant same-site contact/about/timetable links, plus explicit organisation-controlled social links.
- Keep workers unscheduled/disabled until staging acceptance is complete.
- Log counts and failure reasons without logging secrets or unnecessary personal data.

## Staging acceptance tests

### Missing-field research
- A listing with a missing phone number and a matching official contact page creates a private finding with the exact number, page URL, excerpt and observation time.
- A same-name organisation in another town is rejected or marked ambiguous; it must not create a field suggestion.
- A search snippet with no accessible source page creates no proposed value.
- A third-party directory result is visibly labelled as third-party evidence and does not receive official-source confidence.
- A missing social link is suggested only when the organisation's own site links to that exact profile.
- Repeated runs update/deduplicate the same finding rather than creating duplicates.

### Content monitoring
- A changed phone number on the official contact page creates a proposed change with before/after values and source evidence.
- A changed timetable creates a finding only when day/time and qualifiers are extractable without ambiguity.
- An unchanged page creates no change finding.
- A temporarily inaccessible page creates an unable-to-verify result, not a deletion/change suggestion.
- A removed page paragraph or missing extracted field never blanks a listing field.
- Closure findings continue to behave exactly as before and remain separate from ordinary content changes.

### Review and approval
- Opening a finding shows current value, proposed value, source URL, evidence excerpt, checked time and confidence reason.
- Saving a suggestion creates/updates a private draft only.
- The public `bh_activities` row is byte-for-byte unchanged before approval.
- Explicit approval updates only selected fields and records the reviewer.
- If a field changed after the draft snapshot, approval is blocked and the administrator is asked to recheck.
- Rejecting a suggestion leaves the public listing unchanged.

## Delivery order

1. Add pure extraction/normalization rules and offline tests (no network/database).
2. Add source-content observation to the existing website worker without changing closure behavior.
3. Add bounded missing-field research using the existing search provider.
4. Connect both finding types to the existing draft review screen, exposing evidence and before/after values.
5. Run staging-only integration tests against known test listings and verify live listing rows remain unchanged until approval.
6. Only after successful acceptance, consider enabling either worker on staging. Production remains untouched unless separately authorized.
