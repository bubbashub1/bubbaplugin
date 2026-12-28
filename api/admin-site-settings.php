<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/admin-session-guard.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/site-settings-validation.php';

function bhsm_out(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (empty($_SESSION['bh_site_manager_csrf'])) {
    $_SESSION['bh_site_manager_csrf'] = bin2hex(random_bytes(32));
}
$csrf = (string) $_SESSION['bh_site_manager_csrf'];
$defaults = bh_site_manager_default_settings();
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    bhsm_out(405, ['ok' => false, 'error' => 'Method not allowed.']);
}

$phase = 'database_connection';
try {
    $db = bh_mysql();
    $phase = 'settings_table_check';
    $table = $db->query("SHOW TABLES LIKE 'bh_site_settings'")->fetchColumn();

    if ($method === 'GET') {
        if (!$table) {
            bhsm_out(200, ['ok' => true, 'csrf' => $csrf, 'setup_required' => true, 'draft' => $defaults, 'published' => null]);
        }

        $row = $db->query("SELECT draft_json, published_json, updated_at FROM bh_site_settings WHERE setting_id = 1 LIMIT 1")->fetch();
        $draftRaw = $row && $row['draft_json'] ? json_decode((string) $row['draft_json'], true) : null;
        $publishedRaw = $row && $row['published_json'] ? json_decode((string) $row['published_json'], true) : null;
        $draft = is_array($draftRaw) ? array_merge($defaults, $draftRaw) : $defaults;
        $published = is_array($publishedRaw) ? array_merge($defaults, $publishedRaw) : null;

        $draft['homepage_sections'] = array_merge(
            $defaults['homepage_sections'],
            is_array($draftRaw['homepage_sections'] ?? null) ? $draftRaw['homepage_sections'] : []
        );
        $draft['homepage_order'] = is_array($draftRaw['homepage_order'] ?? null)
            ? $draftRaw['homepage_order']
            : $defaults['homepage_order'];

        if ($published !== null) {
            $published['homepage_sections'] = array_merge(
                $defaults['homepage_sections'],
                is_array($publishedRaw['homepage_sections'] ?? null) ? $publishedRaw['homepage_sections'] : []
            );
            $published['homepage_order'] = is_array($publishedRaw['homepage_order'] ?? null)
                ? $publishedRaw['homepage_order']
                : $defaults['homepage_order'];
        }

        bhsm_out(200, [
            'ok' => true,
            'csrf' => $csrf,
            'setup_required' => false,
            'draft' => $draft,
            'published' => $published,
            'updated_at' => $row['updated_at'] ?? null,
        ]);
    }

    // POST is used only by the authenticated admin editor. Reject cross-origin
    // browser requests before reading or applying any settings.
    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '') {
        $requestScheme = !empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off' ? 'https' : 'http';
        $requestHost = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (!bh_site_manager_origin_matches_request($origin, $requestScheme, $requestHost)) {
            bhsm_out(403, ['ok' => false, 'error' => 'This Site Manager request must come from the same website.']);
        }
    }
    if (strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')) === 'cross-site') {
        bhsm_out(403, ['ok' => false, 'error' => 'Cross-site Site Manager requests are not allowed.']);
    }

    $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
    if ($contentLength !== false && $contentLength > 16384) {
        bhsm_out(413, ['ok' => false, 'error' => 'The Site Manager request is too large.']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 16385);
    if (!is_string($raw) || strlen($raw) > 16384) {
        bhsm_out(413, ['ok' => false, 'error' => 'The Site Manager request is too large.']);
    }

    $body = json_decode($raw, true);
    if (!is_array($body) || array_is_list($body)) {
        bhsm_out(400, ['ok' => false, 'error' => 'Invalid request body.']);
    }
    if (!is_string($body['csrf'] ?? null) || !hash_equals($csrf, $body['csrf'])) {
        bhsm_out(403, ['ok' => false, 'error' => 'Security check failed. Refresh the page and try again.']);
    }

    $action = $body['action'] ?? null;
    if (!is_string($action)) {
        bhsm_out(400, ['ok' => false, 'error' => 'Choose a supported Site Manager action.']);
    }

    if ($action === 'setup') {
        if (array_diff(array_keys($body), ['action', 'csrf']) !== []) {
            bhsm_out(400, ['ok' => false, 'error' => 'The setup request contains unsupported fields.']);
        }
        $db->exec("CREATE TABLE IF NOT EXISTS bh_site_settings (
            setting_id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            draft_json MEDIUMTEXT NULL,
            published_json MEDIUMTEXT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $statement = $db->prepare("INSERT IGNORE INTO bh_site_settings (setting_id, draft_json, published_json) VALUES (1, ?, NULL)");
        $statement->execute([json_encode($defaults, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        bhsm_out(200, ['ok' => true, 'csrf' => $csrf, 'message' => 'Site Manager settings storage is ready.']);
    }

    if (!in_array($action, ['save_draft', 'publish'], true)) {
        bhsm_out(400, ['ok' => false, 'error' => 'Choose a supported Site Manager action.']);
    }
    if (array_diff(array_keys($body), ['action', 'csrf', 'settings']) !== []) {
        bhsm_out(400, ['ok' => false, 'error' => 'The settings request contains unsupported fields.']);
    }
    if (!$table) {
        bhsm_out(409, ['ok' => false, 'error' => 'Run the one-time Site Manager setup first.']);
    }

    $validated = bh_site_manager_validate_settings($body['settings'] ?? null);
    if (!$validated['ok']) {
        bhsm_out(422, ['ok' => false, 'error' => $validated['error'] ?? 'Design settings are invalid.']);
    }
    $settings = $validated['settings'];
    $json = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    if ($action === 'save_draft') {
        $statement = $db->prepare("UPDATE bh_site_settings SET draft_json = ? WHERE setting_id = 1");
        $statement->execute([$json]);
        bhsm_out(200, ['ok' => true, 'csrf' => $csrf, 'message' => 'Draft saved. The public website has not been changed.']);
    }

    $statement = $db->prepare("UPDATE bh_site_settings SET draft_json = ?, published_json = ? WHERE setting_id = 1");
    $statement->execute([$json, $json]);
    bhsm_out(200, [
        'ok' => true,
        'csrf' => $csrf,
        'message' => 'Published settings saved. Supported shared design tokens and homepage section visibility and order will apply; some legacy page components still need design-token integration.',
    ]);
} catch (Throwable $error) {
    error_log('Site Manager settings error [' . $phase . ']: ' . $error->getMessage());
    bhsm_out(500, ['ok' => false, 'error' => 'Site Manager request failed during ' . $phase . '. No settings were changed.']);
}
