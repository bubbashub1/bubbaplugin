# Visual Builder document contract — version 1

This is the first structured-content contract for the native Wix-style builder.

- Machine-readable schema: `schemas/page-document-v1.schema.json`
- Schema dialect: JSON Schema 2020-12
- Version: `schema_version: 1`
- Initial blocks: section/container, heading, paragraph, button and image
- Layout controls are deliberately constrained to approved values; no arbitrary HTML, JavaScript, event handlers, CSS declarations or unknown properties are accepted.
- Container nesting is intentionally flat in this stage: each page-level container holds heading, paragraph or button blocks. Containers can be added, reordered and deleted in the private draft. Each has independent background, padding, inner gap, width, minimum height, corner radius, border colour/thickness, horizontal alignment and spacing after. An optional, constrained mobile override object (width, padding, gap, minimum height, radius, border thickness, alignment and spacing after) applies at 600px or narrower and inherits desktop values when absent.
- Page documents are data, not rendered HTML. The public renderer must escape text and validate link destinations before output.
- In the private draft canvas, headings, paragraphs and button labels can be edited by double-clicking the rendered text. Inline editing accepts plain text only; Enter commits, Escape cancels, and Shift+Enter inserts a paragraph line break. Link destinations remain in the inspector.

## Persistence boundary

The schema is a contract only. It does not add a database column, change Page Manager records, or enable editing. Do not save documents or expose edit/publish controls until the server-side validator, draft persistence, revision snapshots, restore path and draft preview have all been implemented and tested.

Legacy pages with `content_html` must continue to render unchanged. A page becomes builder-managed only through an explicit, reviewed conversion or creation flow; never silently convert existing pages.

## Server-side validation requirements

The server must independently enforce the schema and also check:

1. The authenticated administrator has permission to edit the requested page.
2. The request carries the existing Page Manager CSRF token.
3. `schema_version` is supported; unknown versions are rejected.
4. All node IDs are unique across the complete document.
5. Total document size, section count, child count and text lengths remain within limits.
6. Every link destination is parsed and restricted to the approved protocols and same-origin relative paths; protocol-relative URLs and control characters are rejected.
7. The submitted page ID, slug and ownership are checked against the database; clients cannot select a different record by changing payload fields.
8. Draft saves never alter published output. Publishing is a separate explicit action and is atomic.
9. A complete prior document snapshot is written to revision history before every successful update.
10. Invalid documents return a useful validation error and make no partial database changes.

## Acceptance tests before enabling editing

- Accept a valid document containing each of the four v1 block types.
- Reject missing or unsupported schema versions.
- Reject unknown component types, unknown properties and arbitrary HTML/script fields.
- Reject duplicate or malformed IDs.
- Reject invalid heading levels, excessive text, excessive counts and out-of-range spacing.
- Reject `javascript:`, `data:`, protocol-relative URLs, control characters and malformed links.
- Confirm saving a draft does not change the public page.
- Confirm draft preview displays only the saved draft for the authorised admin session.
- Confirm double-click inline edits commit as plain text, Escape cancels, paragraph line breaks survive, and Undo restores the pre-edit text.
- Confirm each update creates a complete revision and restore returns the exact previous document.
- Confirm legacy `content_html` pages and existing Page Manager routes continue to work.

## Scope deliberately deferred

Images/media uploads, columns, freeform drag-and-drop, tablet overrides, templates, navigation editing and Bubba Hub data-backed blocks remain out of scope. The optional mobile-only container overrides are a constrained v1 extension, not a general responsive CSS system.


## Existing media selection — 25 November 2026

The v1 document supports a constrained image block with a same-site path under `/images/general`, `/images/home`, `/images/listings` or `/images/logos`, plus alternative text up to 300 characters. Remote URLs, data URLs, SVG files, traversal paths and unapproved directories are rejected by the PHP validator.

The Visual Builder Media tab reads up to 250 validated raster images from the current deployment through `api/admin-visual-media.php`. The endpoint is administrator-session protected and GET-only; it does not upload, overwrite or delete files. Empty folders return an empty list.

Image blocks support constrained presentation settings: `fit` (`contain` or `cover`), `aspect_ratio` (`auto`, `16:9`, `4:3`, `1:1` or `3:4`) and horizontal/vertical focal positions (`position_x` and `position_y`, integer percentages from 0 to 100). Existing documents omit these optional values and retain natural image dimensions with a centred, contained default. Cropping is visible only when a fixed frame shape and Cover are selected; focal-point controls are disabled otherwise. All values are allow-listed in the PHP validator and remain private-draft presentation data.

The separate File Manager at `/library/` remains a distinct tool. Its existing API is GitHub-backed and hard-coded to `main`, so it must not be used for staging Visual Builder writes or staging uploads. Images are added explicitly to private structured drafts; existing page images are not automatically converted.


## Constrained container gestures — 1 December 2026

The selected private-draft container has pointer/touch handles for width, minimum height and combined corner resizing, plus a grip for reordering containers within the page flow. Resizing uses the existing allow-listed `width` and `min_height` properties; moving changes only the order of top-level section records. Desktop and Tablet gestures update base settings. Mobile gestures update the mobile override, seeded from desktop values when first needed. Keyboard alternatives remain the inspector sliders and Move up/Move down buttons. Gesture changes are draft-only, checkpointed once for Undo, and reverted on pointer cancellation. There is no arbitrary CSS, free-positioning, schema change, public rendering or publishing path.
