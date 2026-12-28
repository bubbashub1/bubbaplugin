# Validator implementation

The pure validator is `api/page-document-validator-v1.php`. It has no database or session dependencies and can be exercised from CLI.

Run:

```sh
php -l api/page-document-validator-v1.php
php tests/page-document-validator-v1.php
```

The validator enforces the supported v1 document types and constrained properties, unique element IDs, text and node-size bounds, colour/spacing/heading/alignment constraints and link restrictions. It returns a structured `ok` and `errors` result and does not write to storage.

## Important

This validator is not yet wired into page-save endpoints. Do not treat the schema or pure tests as enabling builder editing. Before integrating it, add API-level authorization, CSRF, page ownership/slug protections, atomic draft persistence and revision snapshots, and test these against staging.


## Draft-storage API foundation

`api/admin-visual-page-drafts.php` adds a separate, administrator-authenticated draft-document storage endpoint. It requires the existing admin session guard and a session CSRF token, provides an explicit one-time `setup` action for its two isolated tables, validates documents server-side, anchors page title and slug to the existing Page Manager record, rejects archived pages, and snapshots the previous structured draft before replacing it. This storage is separate from legacy `content_html`; it does not publish, render structured documents publicly, convert legacy content, or enable visual editor controls. Staging testing and a reviewed safe renderer are still required.


## Link destination validation

The v1 validator accepts validated HTTP(S) URLs, valid email addresses with the `mailto:` scheme, and telephone numbers with the `tel:` scheme. Same-origin root-relative, fragment and query references are accepted. Protocol-relative URLs, control characters, backslashes, malformed email/telephone destinations, and executable/data schemes are rejected. The public renderer must still escape text and emit only validated href attributes.

## Native Site Manager settings validation

The global design-token and homepage settings payload is validated separately by `api/site-settings-validation.php`. This helper is pure and can be tested without a database or administrator session.

Run:

```sh
php -l api/site-settings-validation.php
php tests/site-settings-validation.php
php -l api/admin-site-settings.php
```

The validator allow-lists the supported colour, font, radius and spacing values; the six known homepage section visibility keys; and a complete, unique six-key homepage order. Omitted homepage fields retain the established defaults for older clients/snapshots. The admin endpoint additionally rejects unknown request-envelope fields, unsupported actions, cross-origin browser writes (scheme, host and effective port are compared), Fetch Metadata requests marked cross-site, and request bodies larger than 16 KiB. These checks do not substitute for staging authentication, CSRF, database persistence and browser QA.
