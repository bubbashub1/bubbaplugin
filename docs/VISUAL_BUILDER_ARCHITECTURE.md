# Bubba Hub Visual Website Builder — Architecture and Stage Plan

## Product decision

Build a native, Wix-style visual website builder inside the existing standalone PHP/JavaScript Bubba Hub application. Do not embed Wix, add WordPress/Gutenberg, or create a second page-management system.

The builder should progressively support visual selection and editing; adding, removing, duplicating and reordering supported sections and blocks; editable text, images, buttons, links, backgrounds, spacing and typography; desktop, tablet and mobile preview; page creation, templates, navigation, drafts, revisions and publishing; and Bubba Hub data-backed blocks using existing APIs.

## Existing systems to integrate

- admin/admin-site-manager.html and api/admin-site-settings.php already provide global design-token drafts and publishing, plus homepage visibility/order.
- admin/admin-page-manager.html, assets/js/admin-page-manager.js, api/admin-pages.php and page.php already manage ordinary content pages, hierarchy, draft/published status, preview, archive/restore and revisions.
- index.html with assets/js/explore.js is the real standalone homepage. Six optional homepage sections have stable data-bh-home-section keys. The hero/search and footer are protected.
- Bubba Hub is not a WordPress-rendered site. Keep the builder native to this app.

Do not duplicate the Page Manager or replace the existing homepage with a new generic page. Evolve these systems around one shared, versioned page-layout model.

## Core architecture

### 1. Component registry

Create a server/client shared allow-list of supported block types. Initial generic blocks: section/container; heading; rich text with restricted safe formatting; image; button/link; spacer/divider; two-column and three-column layout.

Later data-backed blocks: activity/category cards; upcoming activities; venue and regional explorers; events; family and class-leader calls to action.

Each component definition must specify editable properties, defaults, allowed children, responsive properties and renderer. Unknown component types or properties must be rejected or safely ignored. Never allow arbitrary JavaScript, event handlers, script tags or unrestricted CSS from editor content.

### 2. Page document format

Store a versioned JSON document for builder-managed layouts. Proposed shape:

```json
{
  "schema_version": 1,
  "page": { "title": "Example", "slug": "example" },
  "settings": { "max_width": "1200px", "background": "#ffffff" },
  "breakpoints": { "desktop": {}, "tablet": {}, "mobile": {} },
  "sections": [
    {
      "id": "stable-unique-id",
      "type": "section",
      "props": { "background": "#f4f8f7", "padding": 24 },
      "children": [
        { "id": "stable-unique-id", "type": "heading", "props": { "text": "Welcome", "level": 1 } }
      ]
    }
  ]
}
```

This is an illustrative contract, not a live migration. Validate schema version, node count, nesting depth, IDs, component types and every property server-side. Keep content values separate from executable markup.

### 3. Persistence and publishing

Extend the existing Page Manager data model only after a reviewed migration: add nullable builder document JSON to page records; preserve existing content_html pages and render them unchanged; snapshot the complete page document into revision history before every update; keep draft and published state distinct; publish atomically only after server-side validation; provide restore from a prior revision.

For the homepage, use an explicit adapter over the six existing section keys first. Do not attempt to convert the entire homepage DOM into arbitrary editable blocks in one operation. Protect the hero/search, shared header, footer, authentication, directory data and booking workflows.

### 4. Editor experience

The visual editor should have a top toolbar for page selection, save state, undo/redo, device preview and publish; a left panel for Add elements, Sections, Layers, Pages and Media; a centre canvas with clear selection outlines; and a right inspector for content, layout, style and responsive properties.

The canvas should edit a draft document, never mutate the published page. Selection and drag operations must be keyboard accessible; provide move up/down controls as a fallback to drag-and-drop.

### 5. Rendering and responsive behavior

Use one safe renderer for both editor preview and public output, with an editor-only selection layer. Reuse existing site CSS tokens and shared components. Define desktop/tablet/mobile breakpoints and inherit values unless a device override is explicitly set. Do not use arbitrary inline CSS as a substitute for a component design system.

### 6. Media

Integrate with existing upload/media handling only after permissions, storage paths, validation and image processing are audited. Initial image blocks may select existing approved Bubba Hub media. Validate MIME type, file size and image dimensions server-side before enabling uploads.

## Delivery sequence

### Stage 0 — prerequisite audit and recovery
- Confirm current feature branch and PR state.
- Resolve and verify the Site Manager API connection issue on staging; identify whether failure is database connection or table check.
- Complete Page Manager API, preview, revision and routing audit.
- Confirm admin authorization, CSRF, database conventions, CSS loading and current staging deployment.
- Do not merge or deploy live.

### Stage 1 — visual builder shell and read-only canvas
- Add a dedicated Visual Builder entry point from existing Website & Content admin navigation.
- Reuse Page Manager page records and page hierarchy; no duplicate page list.
- Provide page selection and a desktop/tablet/mobile canvas.
- Render an existing managed page in a sandboxed same-origin preview or a safe renderer.
- Add a layers tree and component selection for supported, explicitly registered elements. The first prototype now lists page headings, paragraphs, links, buttons, images and section/article elements; choosing a layer selects the corresponding item in the preview.
- At this stage, selection is read-only; do not offer save/publish for unsupported page content.
- Test mobile usability, admin session behavior and isolation from live/published content.

### Stage 2 — safe text and link editing
- Use the v1 data contract in `schemas/page-document-v1.schema.json` (documented in `docs/VISUAL_BUILDER_DOCUMENT_V1.md`).
- Enable heading, paragraph and button text/link properties only after server-side validation independently enforces the contract, including unique IDs, size limits, safe links and allowed properties.
- Validate and save a draft document without changing the published page.
- Preview draft without publishing; verify authorisation and CSRF protection.
- Snapshot the complete prior document before each update and verify revision restore.

### Stage 3 — sections and layout editing
- Add supported sections and blocks.
- Reorder, duplicate and delete with undo/redo.
- Add constrained columns and spacing controls.
- Preserve protected system components.

### Stage 4 — images and media library
- Select existing media; then implement secure upload if appropriate.
- Add alt text, crop/fit and focal point controls.

### Stage 5 — responsive editing and design controls
- Add per-breakpoint overrides and preview.
- Connect components to global Site Manager design tokens.
- Ensure no horizontal overflow and no destructive layout shifts.

### Stage 6 — page templates, navigation and data blocks
- Save reusable templates.
- Add navigation management.
- Add Bubba Hub data-backed blocks using existing APIs, never copied directory data.

### Stage 7 — production hardening
- Revision history and restore UI.
- Permissions, CSRF, validation and output escaping tests.
- Accessibility and keyboard testing.
- Staging regression suite for homepage, family/leader login, bookings, search, directory and page routing.
- Live release only after explicit user approval.

## Non-negotiable safety rules

- Staging first; never merge or deploy live without explicit approval.
- No WordPress dependency or paid builder dependency.
- No arbitrary HTML/JS editing in the visual canvas.
- Never delete or rewrite protected system functionality.
- Draft previews must not affect public output.
- Preserve old content_html pages and existing routes.
- Every persisted change must be validated and revisioned.
- A passing syntax workflow is not evidence of successful browser/staging behavior.

## First acceptance milestone

The first prototype now provides the editor shell, published managed-page selector, responsive-width preview, clickable element selection, a layers list, and a read-only properties inspector. It has not yet passed staging browser QA. The next milestone should add a validated structured page-document model and safe text/link editing against drafts, while preserving existing legacy HTML pages and revision history.

## Stage 2 backend progress — draft persistence boundary

The existing `api/admin-visual-page-drafts.php` endpoint now provides the first isolated persistence path for structured visual-builder drafts:

- It uses the existing administrator session guard and a session CSRF token.
- Its one-time setup creates only the dedicated `bh_visual_page_documents` and `bh_visual_page_document_revisions` tables, linked to existing Page Manager records. It does not alter `bh_pages`, `bh_page_revisions`, or legacy `content_html`.
- Draft saves validate the v1 document server-side, lock the Page Manager record, reject archived pages, and take page title/slug identity from the database rather than trusting the canvas payload.
- Each replacement of an existing builder draft snapshots the prior JSON document in the builder revision table in the same transaction.
- The API returns the current draft and the latest 30 revision identifiers/timestamps.
- A revision can be restored only to the same page; the current draft is snapshotted before the restore.
- There is deliberately no publish action and no public-renderer integration in this stage. Saving or restoring a builder draft cannot change what visitors see.
- Legacy Page Manager pages are not silently converted. A later editor step must provide an explicit conversion/initialisation preview before any existing page is treated as builder-managed.

The API is backend groundwork only. The current visual-builder screen remains read-only until the editor UI, safe draft preview renderer, and staging tests are connected. A successful PHP syntax workflow alone is not staging sign-off.


## Stage 3 — first draft editing workflow

The visual-builder screen now connects to the isolated draft API for a deliberately limited first editing path:

- The page selector uses published records from the existing Page Manager.
- An administrator explicitly prepares a structured conversion preview from the selected page; it is not automatic.
- The initial converter extracts up to 80 headings, paragraphs and eligible links from the page's main content. It reports how many supported blocks were prepared and warns that images, complex layout, original styling and unsupported elements are not carried into this first simplified draft.
- The draft canvas renders the structured document as escaped text and validated link destinations inside the sandboxed preview. It does not execute page scripts.
- Headings, paragraphs and button/link text and destinations can be edited in the draft inspector.
- Save sends the v1 document to the authenticated draft API. Previous draft snapshots are listed and can be restored after confirmation.
- The editor has no publish control and does not write to Page Manager `content_html` or the public renderer.

This is a controlled first editing slice, not yet a full Wix-style page editor. Do not use the conversion workflow for complex or visually sensitive pages until the user has reviewed its simplified preview. Staging browser QA must verify session behaviour, API setup, selection/edit/save/restore, desktop and mobile canvas, and unchanged public output before this stage is considered ready.


## Stage 3 — constrained section styling controls

The draft inspector now supports selecting a converted section and changing its background colour, inner padding (0–96px) and spacing between child blocks (0–64px). The controls write only allow-listed section properties already enforced by the v1 server validator. The draft iframe updates in place; saving still uses the isolated draft API and does not publish or change legacy page content. This is a first constrained layout control, not arbitrary CSS editing.


## Stage 3 — independent page containers

The Visual Builder treats each top-level section as an editable container. Administrators can add containers, add headings/text/buttons to the selected container, move containers up/down, and delete a container (a page must retain at least one). Each container has constrained settings for background, padding, inner gap, width percentage, minimum height, corner radius, border thickness/colour, horizontal alignment and spacing after. Values are stored in the structured draft and independently validated by the server. This remains draft-only; it does not change the public renderer or Page Manager content.


## Responsive container overrides — first mobile slice

The structured v1 draft model now permits an optional `mobile` property on a container. It supports constrained width, padding, inner gap, minimum height, corner radius, border thickness, horizontal alignment and space after. The editor exposes a separate toggle and controls; values are validated server-side and apply only inside the draft preview at 600px or narrower. Existing documents remain valid and inherit their desktop settings until the override is explicitly enabled. This does not affect public rendering, legacy Page Manager content or any live page. Tablet overrides and public renderer integration remain deferred.


## Stage 3 — duplicate containers

The editor now duplicates a selected draft container immediately after the original. The copy retains layout styling, optional mobile overrides and block content, but remaps the container and every child block ID to prevent collisions. The copy is reselected in the draft canvas. Container and block counts are capped at 40 sections and 80 children per section in the editor; the v1 server validator remains the final save-time authority. A small pure helper is covered by Node tests. Duplication remains private-draft only.


## Branch synchronization audit — 22 November 2026

The `staging-site` base now diverges from this feature branch. The current compare reports 136 commits ahead and 130 behind, with the common ancestor still `dd7dc6c2e9a5e5fc72e2f5573b547ca85d12ee8b`. GitHub's pull-request mergeability indicator has fluctuated after updates. No merge, force-update or automatic synchronization was attempted. Before staging deployment, reconcile this drift through a reviewed merge commit and re-run the full checks; avoid blindly rebasing or overwriting either branch.


## Stage 3 — local draft undo and redo

The Visual Builder now provides a bounded, in-memory history for unsaved structured-draft edits. Undo and redo cover text/link edits, container styling, mobile overrides, adding blocks or containers, moving, duplicating and deleting containers. The history is limited to the most recent 50 checkpoints; text and control edits are grouped from focus until the user moves to another control. The toolbar buttons expose the actions, and Ctrl/Cmd+Z, Ctrl/Cmd+Y and Ctrl/Cmd+Shift+Z are supported outside text-entry controls. History is reset when a page/draft is loaded or a save/restore completes. Undo and redo only change the private in-memory draft; an explicit Save draft request is still required, and no publish action exists. The pure history helper has Node regression coverage for no-op checkpoints, undo/redo, redo invalidation and the history limit.

## Branch synchronization audit — 23 November 2026

The latest comparison with `staging-site` reports 138 feature commits ahead and 156 base commits behind, diverged from common ancestor `dd7dc6c2e9a5e5fc72e2f5573b547ca85d12ee8b`. The current `staging-site` head is `c02d7191b8a9096316bbbf5747f259f7a2c210ca`; the PR still points at the older base SHA and GitHub currently reports `mergeable: false`. Several paths overlap between the two lines of work, including `admin.html`, `index.html` and `assets/css/styles.css`. No branch synchronization, rebase, merge, force-update or deployment was attempted. Continue isolated builder work on the feature branch, then reconcile the overlapping staging changes with a reviewed merge commit and full regression checks before any staging deployment.


## Stage 3 — direct inline text editing (24 November 2026)

The private draft canvas now supports direct text editing for the three existing v1 text-bearing block types: headings, paragraphs and buttons. A single click still selects an element for inspection; a double-click on a marked draft block enters inline editing. Enter commits the edit, Escape cancels it, and Shift+Enter inserts a line break in paragraphs. Pasted content is inserted as plain text. The editor stores only the element's text content, not user-supplied markup; button labels cannot be emptied. Client-side limits mirror the v1 block limits, while the server-side document validator remains authoritative at save time.

Inline editing is available only in the structured private draft preview. Published-page preview remains read-only. It does not add images, arbitrary rich text, HTML, CSS, scripts or public-renderer integration. The inspector remains available for text and link destinations, and the existing draft history captures the pre-edit document so Undo can reverse a committed inline edit.

## Branch synchronization status — 24 November 2026

The feature branch was reconciled with the current `staging-site` head on 23 November using a normal GitHub-generated merge commit. After the 24 November inline-editing work, the verified compare from staging commit `c02d7191b8a9096316bbbf5747f259f7a2c210ca` to feature head `b3d28d7a114a577d04d7bd22cf2dc8d865c449c2` is 150 commits ahead and 0 behind, with the merge base equal to the staging head. This supersedes the earlier 22–23 November drift notes above. No rebase, force update or PR merge was performed.


## Stage 4 — existing media selection (25 November 2026)

The Visual Builder now has a read-only Media inspector tab for selecting existing Bubba Hub raster images and adding them to a selected structured-draft container. The v1 `image` block contains only `src` and `alt`; the source is restricted to approved local image folders and raster extensions. Alternative text is editable in Properties.

The `api/admin-visual-media.php` endpoint uses the shared administrator session guard, accepts GET only, checks real paths and image MIME types, excludes symlinks, caps results at 250 and performs no writes. It reads the current deployment's filesystem, so staging lists staging-deployed assets rather than GitHub `main`. Missing allowed folders return an empty list.

The existing File Manager at `/library/` remains separate. Its `library/api.php` is GitHub-backed and hard-coded to `main` for listing, upload and delete. The Visual Builder must not call those write actions. No image is uploaded, deleted, published or written to a public page by this change.

Navigation remains deferred: the admin navigation subpages are placeholders, the menu manager script lacks its expected editor DOM, and `api/menu.php` creates its table during GET and has no CSRF validation on writes. Harden and integrate the existing menu system before adding another navigation editor.


## Site Manager tool integration — 27 November 2026

The Site Manager landing page provides launch links to the existing Visual Builder and consolidated Navigation & menus editor. It does not create a second page manager, media store or navigation editor. The Navigation Manager continues to use the existing `bh_site_menus` store and saves to the current deployment; use it on staging only during QA. Visual Builder changes remain isolated structured drafts with no publish control. Existing media is selected through the read-only current-deployment inventory endpoint; upload and deletion remain disabled. The Site Manager intentionally does not link to the GitHub-`main`-backed File Manager.

## Stage 5 — image fit, crop and focal-point controls (28 November 2026)

Image blocks can opt into a constrained presentation: contain or cover, one of four fixed frame ratios or the original image ratio, and horizontal/vertical focal positions as integer percentages. Existing image documents remain compatible because the properties are optional and default to contained natural-size rendering centred at 50%/50%. A crop is produced only when Cover is paired with a fixed frame ratio; focal sliders are disabled for combinations where they cannot affect the result. The PHP validator rejects unsupported fit/ratio values, non-integer focal positions and percentages outside 0–100. These properties affect only the private draft iframe; no public renderer, media upload, or publish path is introduced. Automated tests cover legacy defaults, valid crop configurations, invalid values and the generated preview style. Browser QA must still confirm actual crop behaviour in desktop/tablet/mobile preview sizes.


## Stage 5 — constrained visual container gestures (1 December 2026)

The private draft canvas now exposes a drag grip and resize handles on the selected container. The grip reorders top-level containers in normal document flow; it does not create arbitrary absolute positioning or freeform coordinates. The right edge adjusts the existing `width` property (25–100%), the bottom edge adjusts `min_height` (0–800px), and the corner adjusts both. Mouse, pen and touch use Pointer Events with touch gestures restricted to the controls. The existing Width and Minimum height inspector sliders and Move up / Move down buttons remain the keyboard-accessible alternatives.

In Desktop and Tablet preview, resize gestures update the base container properties. In Mobile preview, they update only the container's `mobile` override; if no override exists, the helper seeds it from the current desktop properties before applying the requested size so other mobile layout values do not jump unexpectedly. These properties were already present in the v1 JSON schema and PHP allow-list, so no schema or database migration is required. A single Undo checkpoint is taken at gesture start; pointer cancellation restores the original section/order. Save, revision snapshots and restore continue to use the existing private draft API. No published content, public renderer, Page Manager record or live page is modified.


## Stage 3 — keyboard operation of canvas handles (2 December 2026)

The selected-container canvas handles now support direct keyboard operation as well as Pointer Events. Focus the drag grip and use Up/Down to move the container one position; focus the width or height handle and use its matching arrow keys to resize; the corner handle accepts both axes. Hold Shift for larger steps (20 percentage points or 80px). Each successful keyboard action creates one undo checkpoint, updates the private draft preview and enables Save draft. Boundary moves and clamped size changes are no-ops. The existing inspector sliders and Move up / Move down buttons remain available as alternative controls. Node regression tests cover move boundaries, step sizes, mobile-only resize preservation and unsupported key/axis combinations. This remains private-draft-only; no public renderer, Page Manager record or published content is changed.
