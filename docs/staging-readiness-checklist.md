# Staging readiness: unified Listing Manager and security candidate

This checklist is for the draft integration against staging-site. A passing
fixture or GitHub check does not establish the current hosting database
inventory. Do not merge, deploy, install cron, run workers, or apply migrations
without the appropriate explicit approval.

## Baseline browser smoke check (30 December 2026)

On the currently deployed staging site (not the draft integration commit):
- Home page loaded and linked to the Directory.
- Directory reported 1,101 activities. A keyword search returned six matches.
- One public activity detail rendered its price, location, organiser and
  timetable. Its Back to activities link resolved under /activity/ and returned
  404. The candidate corrects root-relative navigation in activity, organiser,
  and organiser terms pages; the new automated test checks rewritten paths.
- The read-only schema endpoint returned Admin login required when unauthenticated.
  This is expected access control, not confirmation of schema compatibility.

No site content, account records, settings, cron jobs or database schema were
intentionally changed during this inspection.

## Read-only database verification

Use the existing authorised staging database connection, not a new database.
The checked-in [inventory SQL](../database/audits/staging-readonly-inventory.sql)
contains only SELECTs against metadata. Run against the independently verified
staging database, and keep the results private. It includes actual table
names, column types and nullability, indexes, foreign keys and approximate
counts; not family, activity, booking, payment, or other application records.
Database name is shown for local target verification and may be redacted before
sharing. Empty/missing metadata is not permission to create a duplicate table.

Alternatively the existing authenticated
`/api/admin-listing-schema-diagnostic.php` reports the listing-specific tables.
The candidate CLI `api/listing-checker-preflight.php` only inspects metadata and
the current configuration; compare its fingerprint with the authenticated
candidate web endpoint if the same candidate is deployed only to a separately
authorised staging test environment.

### Code-required groups (actual current presence unknown)

| Group | Inspect first |
|---|---|
| Activities and organisers | bh_activities, bh_organisers, bh_venues; verified user_id links, including unlinked or ambiguous legacy accounts |
| Venue and timetable | bh_activity_venues, bh_activity_schedules, bh_sessions; detect direct-venue or activity-owned schedules; do not require both layouts |
| Listing Checker | bh_listing_checker_settings, bh_listing_discovery_terms, bh_listing_check_runs, bh_listing_check_queue, bh_listing_check_findings |
| Existing user/account | bh_users (id, email, password_hash, role, status, email_verified_at), bh_password_resets, bh_email_verifications, bh_social_accounts, bh_login_email_changes |
| Other systems | Existing bh_ and WordPress-prefixed family/profile/planner tables, bookings/consents, Expo/admissions, sheet sync and legacy listing history: inventory only; never replace or merge automatically |

The read-only SQL does not read any account rows. An authorised separate
aggregate-only linkage review may be needed before enabling leader assignment.

### Proposed migration review (not approved or applied)

| File | Intended effect | Before any application |
|---|---|---|
| database/listing-checker-schema.sql | Creates the five checker structures and seeds missing default settings/terms only | Inspect actual table shapes and keys. Do not run the broad installer if existing structures can be reused. Do not enable workers. |
| database/migrations/20261227_listing_checker_research_type.sql | Adds the research member to the runs/findings check_type enum and seeds missing research settings | Verify actual enums, existing types and settings first. If an unexpected enum member exists, stop; do not narrow it or coerce data. Fresh schema already defines research. |
| database/migrations/20261227_listing_checker_ai_settings.sql | Inserts the missing research_ai_enabled setting as 0 | Confirm settings table and key constraint. Preserve existing values. AI remains off unless separately approved. |
| database/migrations/20261230_login_email_changes.sql | Adds the pending verified login-email-change table with unique user and expiry index | Check whether it already exists and whether actual columns and keys match. Never output token hashes or email records. |

The current source also contains legacy runtime schema creation/alter paths
(e.g. account rate limits, email verification and password resets; some admin
listing/CSV paths). Do not exercise such flows against the hosting database
until schema readiness is known and any potential DDL or test writes have been
explicitly authorised. A disposable test database is the appropriate place to
exercise them before acceptance. The inventory itself makes no changes.

The default research enabled flag is 0; the SQL seeds research_paused as 0.
An earlier design note described research as paused. The actual worker flags
are unknown: do not infer the staging values and do not change them. Once the
settings table is verified, an authorised read-only review can inspect only the
known worker control flags (health_enabled, discovery_enabled, research_enabled,
monitor_enabled, research_paused, research_run_now, research_ai_enabled).
Do not enable any worker or schedule any cron as part of readiness.

## Acceptance gates

1. All draft CI passes (including public pretty-route regression).
2. Actual staging target and metadata inventory verified, with exact missing
   columns/relationships identified; no speculative migrations.
3. Agree any additive migration separately after offline simulation, backup and
   rollback review. Never apply to live without separate approval.
4. Authorised staging browser test using synthetic accounts and appropriate
   data-write approval: administrator and customer login, legacy account links,
   expired/wrong-cookie denial, listing health, individual research approval,
   private drafts, timetable, import/export, and privacy.
5. Verify hosting denies direct child image URLs, and owner-authorised image
   requests work. Confirm permissions and rollback path. Then decide staging
   release separately. Production and archived Expo remain out of scope.
