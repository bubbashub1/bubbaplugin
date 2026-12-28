# Listing Manager daily workflow

This is a code-only feature-branch change. It does not install tables, enable a
worker, add server cron jobs or change database connection configuration.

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
  unsupported data stay attached to the finding. Exact canonical archived
  URLs do not return as new records; different URLs for the same identity
  may still require duplicate review.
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
no connection or credentials are changed here.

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
Explicitly free listings are not missing a price. No source table or database
connection is changed by this update.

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
