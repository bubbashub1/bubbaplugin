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

## 31 December staging column-export comparison

The supplied staging schema export (metadata only) contains all five checker
structures and both legacy and modern timetable relationships. Runs and findings
currently use `ENUM('health','discovery')`; the existing additive research-type
migration is required, not a broad reinstall. Queue enum remains unchanged.
Research now refuses to claim a run or advance its cursor if storage is not ready;
admin enable/resume/run-now requests fail clearly until that prerequisite is met.
Existing settings and histories must be preserved. The migration was not run.

The existing venue table requires both naming conventions: `name` is non-null
without a default while `venue_name` is the legacy field. Discovery writes both
when installed (or the supported field on older schemas). The public venue index
excludes a venue owned only by an unpublished activity until publishing. The
organiser table lacks `slug` and `status`; retain new-organiser evidence privately
in the finding or select an existing organiser. Do not add speculative fields or
create a publicly visible organiser to circumvent a draft requirement.

The staging export shows blank COLUMN_KEY and EXTRA for core activities, organisers,
venues, sessions, schedules and users, unlike WordPress. This is a serious
write-isolation question, not proof of missing keys: those objects may be views.
The updated diagnostic reports TABLE_TYPE, ENGINE and identity metadata; it
separately flags unsafe write storage. Do not alter keys, create replacement
tables, write through views, or enable workers on this evidence alone. Confirm
base-table/engine or view provenance and web/CLI connection identity first.
No hosting identifiers, data rows, credentials or raw schema export are committed.

Further review of the metadata (149 tables, 1,375 column definitions) identified legacy activity prices and the explicit free price type, nullable schedule venue IDs, and nullable direct venue ownership. Health and research now recognise the existing price/free fields without proposing conflicting prices, and public/health schedule reads accept a valid activity-owned unassigned schedule but exclude orphaned non-null venue references. Related venue reads select a single proven junction/direct/scheduled venue, and approval only writes a sole exclusive proven venue. If private organiser creation is not supported but activity.organiser_id is nullable, a private activity draft may retain proposed organiser details in the finding without creating a public organiser; nonnullable schemas still require selecting an existing organiser. Existing draft-venue visibility gates remain in place. Approval verifies actual unique ID indexes and generated ID metadata before saving. Sanitised fixture tests exercise these layouts; no raw database metadata or record data is included.

### Staging directory identity confirmation

The administrator's follow-up metadata confirms the five core activity, organiser, venue, modern schedule and legacy session objects are InnoDB base tables (not views) and all report NULL AUTO_INCREMENT. The earlier column export did not report keys or extra identity attributes for these IDs. The next read-only step is the [aggregate ID integrity check](../database/audits/staging-directory-id-integrity.sql); verify actual indexes separately before designing any additive constraints. A zero duplicate/invalid count does not establish a durable key or give permission to alter a table. Do not renumber IDs, copy/replace tables, introduce speculative foreign keys, or apply either identity or research migrations until separately approved after backup, relationship review and disposable staging simulation. Core directory identity constraints should match verified production structure where appropriate; archived Expo data remains untouched.

The scheduled workers now refuse to attach findings, create runs, advance cursors or claim requests when a required directory/checker record ID is not protected by an actual non-null unique single-column index. Individual queueing and enable/resume/run requests are guarded too; disabling and pausing remain available. Read-only directory views and health review stay available. The write guard separately requires generated IDs for newly created rows. No actual hosting settings or records were changed.

### Staging ID aggregate results (31 December)

An authorised counts-only integrity check found 1,308 activities, 320 organisers, 1,037 venues, one modern schedule and 237 legacy sessions. All five showed zero duplicate IDs. One organiser and one legacy session have an invalid ID; the earlier column metadata shows both IDs are non-null unsigned integers, so the invalid value is zero. Do not delete either record, assume zero references belong to that organiser, or rely on ALTER TABLE implicitly renumbering zero values. To verify reference semantics, run the separate [counts-only zero-reference audit](../database/audits/staging-zero-id-references.sql) on the existing staging schema. This checks explicit organiser fields and a possible notification slot reference; application-level/polymorphic references and real FKs still need review. Any new identity mapping must preserve the records, use a verified positive destination and explicit agreement, and be tested in disposable storage plus backup/rollback review before a hosting change. The worker guard additionally probes indexed IDs for non-positive values, including timetable IDs when present; no identity repairs or migrations were executed.


### Identity repair review (no database changes)

The supplied aggregate results confirm all seven inspected objects are InnoDB
base tables. The five core directory tables contain 2,903 rows with no excess
duplicate/null IDs; one organiser and one session nevertheless have ID zero.
Activities (1,308), venues (1,037) and schedules (1) have no zero IDs. The
activity/venue junction has no excess duplicate/null pairs. The user table
contains 18 rows, with three excess duplicate/null identities and four null or
zero IDs. Do not infer account ownership from these counts or merge, delete or
renumber accounts. Production metadata in the supplied export reports generated
primary IDs and the composite junction primary key; it is a comparison only.

A new CLI-only review planner, `api/listing-checker-identity-plan.php`, performs
metadata and aggregate SELECTs using the existing database connection. It requires
an independently verified staging database name (`BH_APPROVED_STAGING_DATABASE`)
and connection fingerprint (`BH_APPROVED_STAGING_FINGERPRINT`) from the
approved staging preflight/diagnostic. It requires the hosting staging_html
document root and refuses a mismatched target or web
requests. It has no apply mode and returns only counts, reasons and candidate SQL
text, not data rows. A blocked table results in a nonzero exit code. There is no
need for the administrator to rerun individual count queries.

Only activities, venues, schedules and the activity/venue junction can qualify
for an additive key proposal, subject to fresh positive unique IDs/pairs,
matching unsigned BIGINT definitions, no conflicting primary/generated IDs,
visible foreign-key dependencies or triggers, and expected column attributes.
The junction still needs a positive-ID check. Organisers, sessions and users
remain manual-review-only even if a later count appears clean. Existing compliant
keys are a no-op. Metadata visibility can be incomplete: explicitly review
grants, cross-schema dependencies, related rows, triggers and application-level
references; inspect a backup and restore test, maintenance/locking impact and
fresh counts before approving any staging-only change. The planner does not
authorise executing candidate SQL. CI tests apply candidate DDL solely to an
isolated, synthetic MySQL database on loopback and verify that existing IDs
survive and new IDs are generated. Never run those fixtures on hosting. Do not
enable CRON or deploy/merge based solely on this report.
