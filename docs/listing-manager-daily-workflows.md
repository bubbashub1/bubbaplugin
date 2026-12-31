# Listing Manager daily workflow

This is a code-only feature-branch change. It does not install tables, enable a
worker, add server cron jobs or change deployed database credentials.

## Four independent workers

- Existing listing health: checks a daily A–Z batch and records missing fields.
- Missing information research: uses its own A–Z cursor, bounded public-
  HTTPS fetches and independent field-level review. Only admin-approved
  supported scalar activity fields are applied. Reviewed timetable evidence can
  be saved separately only after the admin confirms the recurring session and venue.
- New listing discovery: writes private candidate records to the existing
  findings table. An administrator can edit and save a candidate, archive it
  by rejecting it, reopen a rejected candidate, or create an unpublished
  directory draft using an existing organiser or explicitly creating a private new
  organiser and optionally a directly owned venue. Candidate evidence and
  unsupported data stay attached to the finding. Archived source URLs and specific activity/location identities do not
  return as new records. Weak or ambiguous matches are flagged for review,
  never automatically discarded.
- Ongoing activity monitor (listing-checker-monitor-cron.php): independently
  checks existing listings for explicit dated event signals and possible
  closure language. It never changes listing status. Unverified/no evidence
  is not proof of closure. Uses existing health run/finding categories with a
  distinct worker marker, so no new enum/table is required.

Every worker claims one local calendar-day slot under its own existing or
dedicated advisory lock. The schedule is configurable in admin; default
preferred time is 02:00 Europe/London. The server must invoke the CLI scripts
during their permitted window; only one scheduled attempt per worker per day
runs. Explicit queued manual runs may bypass the calendar guard but still
require an enabled, unpaused worker and permitted day/window. Failed scheduled
attempts can be investigated and manually retried. Each listing cursor is
stored using existing settings rows. Do not install or enable workers until
the current staging schema, existing scheduler and deployment path have
been independently verified and approved.

## Release gates

1. GitHub PHP lint, offline tests and disposable MySQL migration simulation.
2. Read-only verification of the actual staging tables and columns (the
   repository schema is not a live inventory), including the existing
   organiser, venue and session relationships.
3. Verify the admin permissions and private draft flow on authorised staging
   before scheduling any workers. No live migration, activation or deployment
   without explicit approval.

The current standalone API uses the existing bh_mysql() connection helper;
no deployed credentials or hosting configuration are changed here.

## Current directory database verification

Both the public directory and all Listing Manager workers use the existing
`api/db.php` / `bh_mysql()` connector. The admin settings page shows read-only
schema compatibility from the authenticated
`/api/admin-listing-schema-diagnostic.php` endpoint. It reports the active
database, connection fingerprint, existing columns and relationship support,
without reading any listing rows, creating tables or exposing credentials.
The CLI preflight reports the same fingerprint: compare it with the web
diagnostic on the intended staging environment before activation. A matching
fingerprint is a target identity check, not evidence of permission to deploy.

The health checker follows the public directory's activity-owned
`bh_activity_schedules` and direct-venue legacy `bh_sessions` relationships.
A shared venue does not automatically confer ownership of its sessions.
Existing modern schedules take precedence over legacy rows for that venue.
Explicitly free listings are not missing a price. No source table or live database
connection is changed by this code-only update.

If metadata is missing or incompatible, report the precise gap; do not infer
that a replacement database or table is needed. Request authorised read-only
verification of the intended staging database before any installation,
migration, publishing, or scheduling.

## Explicit directory approval

Discovery review can save edits privately, or create an activity in draft
status in the existing directory. Select an existing organiser or explicitly
enter a new organiser name (created as a private draft, never a user account).
An optional verified venue is created only where the existing schema supports
direct activity ownership. Existing organiser rows are never overwritten.
Unsupported scalar activity fields remain attached to the review record and
are reported rather than dropped.

A missing timetable suggestion is only evidence. The admin review form requires
a listing-owned/shared linked venue when supported, a confirmed weekday, start
and end time, and explicit confirmation of weekly recurrence. Only after
approval does it append one session to the existing directory. For directly
owned venues it follows Activity Manager's `bh_sessions` storage unless there
are modern schedule rows for the selected activity and venue; in that case it
uses `bh_activity_schedules`. Shared venue sessions are never assigned to
another activity. If an active timetable has appeared since the finding, the
request is refused. Existing session rows are never deleted or replaced.

Each directory write and the associated finding decision must be transactional;
the write path stops if the relevant current tables are not InnoDB. The new
write paths have disposable MySQL fixtures in PR CI, not a new production
database or migration. Actual staging schema and scheduler verification remain
release gates.


### Research approval for related records

The research worker reads organiser contact information and existing venue location
through the same directory relationships as the public Activity API. Approving
a suggestion shows its exact destination (activity, organiser or venue). A
missing activity-level website, email or phone can be filled on an existing
organiser only when it is exclusively linked to that listing. Town and postcode
can be filled on a sole existing venue if no other activity references it
through direct ownership, the venue junction or modern schedules. Shared,
ambiguous, already populated and unsupported fields stay manual-review only.
No related record is created by this action. The server locks and rechecks the
current destination against the displayed selection, validates the stored
suggestion, writes only selected empty columns, and records its table, column
and record ID in the existing finding audit. If anything has changed, the
entire approval is rejected for refresh and review.


### Discovery archive and duplicate identity

Archive and Restore are explicit admin actions on the original finding
(review_status = rejected or new), retaining its reviewed activity name,
venue, town and postcode in candidate_json. An archived record is never
automatically restored. No archive table, replacement directory or migration
is introduced. Corrected title/location details shown when you archive are
retained even without saving a directory draft. A manually restored finding
remains the original record, not another candidate.

Discovery indexes all historic discovery findings and existing directory
activities (including drafts), with directly owned or junction-linked venue
details where present. Tracking-parameter, scheme and conventional www URL
variants match the same finding. Across different URLs, automatic exclusion
requires an exact distinctive activity title plus a full UK postcode or
exact venue and town; an activity-specific structured event/location can also
corroborate the identity. Generic organiser names, shared directory URLs,
broad regions, different explicit locations and uncertain matches do not
establish the same activity. Close matches are displayed as archive or existing
directory warnings for manual review. Missing identity evidence remains a
limitation: no crawler can reliably recognise every renamed or relocated group.

A short database advisory lock coordinates candidate inserts with archive,
restore and discovery draft review; the worker checks archive decisions made
during its run before inserting a result. Its run summary reports
archived_suppressed separately from existing-directory and overall duplicate
counts. No network requests are made by the offline identity/approval tests.

### Listing Health review consistency

The live read-only health overview and the scheduled health worker use the same price and activity-specific timetable rules. Free/zero prices count as present; unsupported schema fields are not marked missing. A linked venue address can satisfy location; malformed phone formats trigger review warnings. `remaining_first_check` (also the legacy `remaining` key) counts existing activities (including those not yet queued) that have never had a successful health inspection, not listings due for a subsequent daily check. The overview retains its 5,000-record safety limit and makes partial coverage explicit when exceeded. A–Z and 50-row UI paging apply within the loaded overview; the daily worker is not limited to those 5,000 rows.

### Individual saved-listing health check

The activity editor now has a Listing Health & Checks panel with a queue button, last successful check and saved findings. Requests use one existing settings row (`health_manual_target_id`) and the same `bh_listing_checker_health` lock as the CLI worker. A second different target cannot replace a queued request. An individual request runs only its chosen activity, independently of the daily batch cursor and run-now flag. It is not a web research request and does not modify directory rows. It still respects enabled/paused status and permitted days/time windows; unlike older #1123 it does not bypass the safety switch. It waits until the next eligible invocation of the existing server worker. No new schema or cron is required. Before staging activation, verify admin expiry, persistent settings, the actual scheduler and one-listing isolation on the staging database.

### Staging integration and private database configuration

The release candidate includes the staging authentication/session and Classic Editor fixes previously reviewed in #1130. The staging connector requires the private sibling `database-config-staging_html.php` configuration (including a staging host request with a port or trailing dot); it refuses shared deployment, public-root credentials and WordPress fallbacks. A valid private file can still be misconfigured to point to production. Verify the actual staging database identity and compare web/CLI fingerprints to production before deploying, preparing tables or activating workers. The isolation regression only tests synthetic configuration failures; it does not establish the hosting environment's actual database target.

### Hosting cron checklist (supersedes the separate research-only setup guide)

After staging isolation and database compatibility have been verified, check the actual eWebAll scheduled jobs and PHP CLI executable. Use the Staging Listing Checker settings page's four commands with the verified `staging_html` path. A four-hour interval with staggered minutes allows queued requests to be picked up while the daily claim prevents repeat scheduled batches. Do not copy commands into `public_html` or activate them before staging approval. Initially enable only the worker under test, set a small batch and request budget, queue an explicit check, wait for the next eligible invocation, confirm the run/evidence in the review queue and pause again. Automatic research suggestions remain separate from explicit approval; an individual health check is local data validation only.

### Existing-source content monitoring (reconciles #1091 and #1124)

The existing daily Activity Monitor now uses the successful fetch of the **activity's saved HTTPS website** to observe supported content, with no extra search request, worker, database connection or table. It excludes known directory/social hosts, requires matching activity wording plus the known locality (or a matching distinctive domain where no locality is known), and refuses ambiguous multiple values. Results from search-engine snippets, shared organiser websites and failed fetches do not propose replacements. A matched page is still only evidence, not proof of source ownership.

- A clear difference between a populated activity contact, social or booking field and the observed value creates a private `source_content_change` finding. An unchanged or rejected suggestion is not repeatedly queued. A later different successful observation resolves superseded pending findings while retaining evidence and review history.
- The latest successful observation per exact source is stored as a private `source_content_observation` record in the same `bh_listing_check_findings` table, hidden from ordinary queue filters/counts. The observation contains only extracted values, evidence and timestamps, not entire pages. Missing/ambiguous information does not erase previous observations or listing fields. Changing a stored website invalidates prior approval consent. A first mismatch is distinguished from a change relative to a previous successful observation.
- Approval is a **separate, explicit** action on the existing queue. It checks the original listing title, saved source, exact old value, the latest observed value and the finding's pending status under transaction/row locks. Only the selected supported direct activity column (`contact_phone`, `contact_email`, `facebook_url`, `instagram_url`, `booking_url`) can change. The applied value, old value, admin username and timestamp are retained in the finding. No organiser, venue, date-confirmation, publication or session fields are overwritten.
- Changed opening-hours or timetable phrases, changed page metadata descriptions and ambiguous or qualified prices are manual-review evidence only. A clear unqualified GBP per-session price for a currently paid per-session listing can be individually approved when no separate session or booking price is present. Qualifiers stay in the evidence; a monitored website cannot replace the schedule or choose a new price automatically. Unsupported, ambiguous, absent, redirected or inaccessible source content is a no-op. Website relocation, address/postcode changes, multi-page crawling, and qualifier-only price changes are not automatically detected in this phase. Check related/shared organiser or venue details manually.
- The existing running/closure evidence is independent: failed content extraction does not resolve closure findings, and content candidates are not generated from pages explicitly indicating possible closure. The monitor's existing enable/pause/window controls apply; workers remain unscheduled and disabled until staging verification.

The new CI fixture exercises identity, ambiguity, evidence preservation, first vs later observations, deduplication and supersession, private snapshots, failed/empty source behavior, explicit approval, stale data conflicts and one-column-only replacement on disposable MySQL. Actual source availability and administrator browser acceptance still require staging testing.

#### Availability and queue navigation

The saved-site observation also records the latest successful/unsuccessful safe-fetch attempt and consecutive unverified count. Two consecutive unsuccessful checks create one `source_availability_warning`, never a closure or deletion finding. Successful later fetches resolve only pending availability warnings; extracted fields and closure findings remain unchanged. Archived/closed activities cannot receive new content-change observations or replacements. No previous historical scan tables are removed or altered.

The existing review queue now has separately scoped Health, Missing-information research, Website changes, Discoveries and Activity/website-availability views. Counts and pagination are scoped server-side. Internal source observations are not shown even under All findings. The Activities and Listings admin pages link directly into the same Listing Manager. The older multi-worker monitor architecture and full per-page snapshot history are intentionally not added; its source branch is retained for recovery.

#### Public directory compatibility

The public Activity API now discovers the installed direct-venue, junction and activity-owned schedule relationships read-only. It combines known venue links without duplicate venue cards, uses schedule-owned venues even when `bh_venues.activity_id` does not exist, and does not query optional missing schedule/session columns. Direct legacy venue sessions remain private to their owning activity and are not mixed with another activity sharing that location. The day filter follows the same modern-over-legacy precedence. Unsupported relationships return no linked venue/session data rather than querying nonexistent columns. Existing publication filtering and no-write behavior remain unchanged. A disposable MySQL API fixture covers legacy-only, mixed, schedule-only, and unavailable relationships. This does not establish the actual eWebAll schema.


### Venue assignment and reviewer consistency

The Venue Directory now has an Assign listings action using the installed `bh_activity_venues` junction only. Search does not clear hidden selections. The save applies a transactional difference, not a delete/reinsert of every link. Original owners, primary links and activity/venue timetable or booking references are protected; archived listings cannot receive new links. Existing assignment metadata stays intact, concurrent edits require reopening the dialog, and an unsupported/missing relationship table is reported without creating one. Legacy venue removal/merge paths are blocked where a shared, modern timetable or booking reference exists. Cross-activity merging and moving sessions between listings are deliberately not enabled.

A revision of the exact displayed evidence and review status is required when saving a discovery draft, creating a draft, applying research, applying a confirmed timetable or changing a populated contact/link. If a worker or another reviewer refreshes the finding, approval requires reloading it. Archived activities cannot receive research or timetable writes. Existing timetable replacement remains manual; missing timetables can now be filled with up to 20 individually verified weekly rows in one atomic approval. Simple populated paid per-session prices can be approved under the strict conditions above. Missing eligible fields may still be individually applied. Verify shared locations in the actual staging editor before using this workflow.


The single-location Directory selector uses six sectors; Listings, Events (the existing upcoming activity-session view, not yet a separately populated events inventory) and Businesses have connected views. Childcare & Schools, Places & Days Out and School Clubs show honest unavailable states until their data and workflows are ready. Long sector slug aliases resolve to the existing internal short keys. Do not deploy the older #1078 shell over the more complete current Directory.

### Read-only duplicate and category review

Listing Health shows candidate duplicates in the scanned rows, not confirmed duplicates. A same-title/full-postcode match has stronger location evidence; the same normalised title, town and venue or organiser has weaker evidence. Conflicting known postcodes suppress weaker matches. Even stronger matches may represent distinct sessions. Use the displayed other listing IDs to review the original records; never merge or delete based on the scan alone. Category consistency reports exact label variants differing in case, punctuation or ampersand/and, with original labels preserved. Review filters isolate missing prices, booking links and timetables; unsupported database fields remain unassessed. Scan limits are shown and results do not claim coverage beyond the loaded rows. No additional database schema or mutation is required.

### Research request and completion safeguards

Research reserves at least one remaining external request for fetching evidence
from the search result. A one-request budget cannot support verified research;
its run summary reports `insufficient_research_budget` and the alphabetical
cursor is not advanced. Bing result wrappers are decoded locally before the
existing HTTPS/DNS validation and fetch, including in Activity Monitor.
A seven-day no-suggestions cooldown requires all planned queries and eligible
source verification to complete for that same listing; failed, truncated or
unusable evidence does not start the cooldown. The conservative four-page cap
can therefore leave some fields eligible on the next alphabetical pass.
When the existing activity schema has a status field, Research and Activity
Monitor skip archived, closed, trash and deleted activities. Health's local
inspection coverage and Discovery's separate rejected-candidate archive are
unchanged. Older schemas without status retain their existing coverage.
