<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function bh_hub_json(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    require __DIR__ . '/db.php';
    require_once __DIR__ . '/child-avatar-storage.php';

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('BUBBAHUBSESSID');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    $userId = (int)($_SESSION['bh_user_id'] ?? 0);
    $adminOnly = !empty($_SESSION['bh_admin_authenticated']) && $userId < 1;
    if ($userId < 1 && !$adminOnly) {
        bh_hub_json(401, ['ok' => false, 'error' => 'login_required', 'message' => 'Please sign in to use My Hub.']);
    }

    if ($adminOnly && ($_GET['view'] ?? '') === 'child_avatar') {
        bh_hub_json(401, ['ok' => false, 'error' => 'login_required']);
    }

    if ($adminOnly && $_SERVER['REQUEST_METHOD'] === 'GET') {
        if (!isset($_SESSION['bh_csrf'])) {
            $_SESSION['bh_csrf'] = bin2hex(random_bytes(24));
        }
        bh_hub_json(200, [
            'ok' => true,
            'admin_mode' => true,
            'user' => ['id' => 0, 'email' => 'Admin access', 'role' => 'admin', 'status' => 'active'],
            'children' => [],
            'bumps' => [],
            'saved' => [],
            'planner' => [],
            'bookings' => [],
            'csrf' => $_SESSION['bh_csrf'],
        ]);
    }

    $db = bh_mysql();

    $userStmt = $db->prepare("SELECT id,email,role,status FROM bh_users WHERE id=? LIMIT 1");
    $userStmt->execute([$userId]);
    $user = $userStmt->fetch();
    if (!$user || ($user['status'] ?? '') !== 'active') {
        bh_hub_json(401, ['ok' => false, 'error' => 'login_required']);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['view'] ?? '') === 'child_avatar') {
        $childId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($childId === false) bh_hub_json(404, ['ok' => false, 'error' => 'avatar_not_found']);
        $stmt = $db->prepare("SELECT photo_path FROM bh_children WHERE id=? AND user_id=? LIMIT 1");
        $stmt->execute([$childId, $userId]);
        $stored = $stmt->fetchColumn();
        $file = bh_hub_child_avatar_file((int)$childId, is_string($stored) ? $stored : null);
        if ($file === null) bh_hub_json(404, ['ok' => false, 'error' => 'avatar_not_found']);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file);
        $allowed = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        if ($mime !== ($allowed[pathinfo($file, PATHINFO_EXTENSION)] ?? null)) {
            bh_hub_json(404, ['ok' => false, 'error' => 'avatar_not_found']);
        }
        $stream = @fopen($file, 'rb');
        if ($stream === false) bh_hub_json(404, ['ok' => false, 'error' => 'avatar_not_found']);
        session_write_close();
        header('Content-Type: ' . $mime);
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff');
        header('Vary: Cookie');
        header('Cross-Origin-Resource-Policy: same-origin');
        fpassthru($stream);
        fclose($stream);
        exit;
    }

    // Self-heal the small account tables on older deployments. The app must not
    // return a PHP 500 simply because the DB schema was created before My Hub.
    // These are all bh_* tables and are safe to create when absent.
    $db->exec("CREATE TABLE IF NOT EXISTS bh_children (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,name VARCHAR(120) NOT NULL,gender VARCHAR(40) NULL,photo_path VARCHAR(500) NULL,date_of_birth DATE NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,INDEX idx_child_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS bh_bumps (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,nickname VARCHAR(120) NULL,photo_path VARCHAR(500) NULL,due_date DATE NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,INDEX idx_bump_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS bh_saved_activities (user_id BIGINT UNSIGNED NOT NULL,activity_id BIGINT UNSIGNED NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(user_id,activity_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS bh_planner (user_id BIGINT UNSIGNED NOT NULL,activity_id BIGINT UNSIGNED NOT NULL,visited TINYINT(1) NOT NULL DEFAULT 0,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,PRIMARY KEY(user_id,activity_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Existing My Hub tables may pre-date newer profile fields. CREATE TABLE IF
    // NOT EXISTS does not upgrade an existing table, so add missing columns safely
    // before any SELECT/INSERT uses them.
    $ensureColumn = static function (PDO $db, string $table, string $column, string $definition): void {
        try {
            $check = $db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
            $check->execute([$table, $column]);
            if ((int)$check->fetchColumn() === 0) {
                $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            }
        } catch (Throwable $ignored) {
            // The main request will still return a normal JSON error if the
            // deployment user cannot alter the table.
        }
    };

    foreach ([
        ['bh_children','name','VARCHAR(120) NOT NULL'],
        ['bh_children','gender','VARCHAR(40) NULL'],
        ['bh_children','photo_path','VARCHAR(500) NULL'],
        ['bh_children','date_of_birth','DATE NULL'],
        ['bh_children','nap_pattern',"VARCHAR(20) NOT NULL DEFAULT 'varies'"],
        ['bh_children','nap_morning_start','TIME NULL'],
        ['bh_children','nap_morning_end','TIME NULL'],
        ['bh_children','nap_afternoon_start','TIME NULL'],
        ['bh_children','nap_afternoon_end','TIME NULL'],
        ['bh_children','support_needs','TEXT NULL'],
        ['bh_children','created_at','DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP'],
        ['bh_children','updated_at','DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'],
        ['bh_bumps','nickname','VARCHAR(120) NULL'],
        ['bh_bumps','photo_path','VARCHAR(500) NULL'],
        ['bh_bumps','due_date','DATE NULL'],
        ['bh_bumps','created_at','DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP'],
        ['bh_bumps','updated_at','DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'],
    ] as [$table,$column,$definition]) {
        $ensureColumn($db, $table, $column, $definition);
    }
    if (!isset($_SESSION['bh_csrf'])) {
        $_SESSION['bh_csrf'] = bin2hex(random_bytes(24));
    }

    if ($adminOnly) {
        bh_hub_json(403, ['ok' => false, 'error' => 'admin_read_only', 'message' => 'Family data changes require a family account.']);
    }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        // Family page only needs child/bump data. Keep this path independent of
        // optional saved/planner/booking tables so one missing optional table
        // cannot leave the family page stuck loading.
        if (($_GET['view'] ?? '') === 'family') {
            $stmt = $db->prepare("SELECT id,name,gender,photo_path,date_of_birth,nap_pattern,nap_morning_start,nap_morning_end,nap_afternoon_start,nap_afternoon_end,support_needs,created_at,updated_at FROM bh_children WHERE user_id=? ORDER BY date_of_birth IS NULL,date_of_birth,name");
            $stmt->execute([$userId]);
            $children = bh_hub_child_avatar_urls($stmt->fetchAll());
            foreach ($children as &$child) { $child['support_needs'] = json_decode((string)($child['support_needs'] ?? '[]'), true) ?: []; }
            unset($child);

            $stmt = $db->prepare("SELECT id,nickname,photo_path,due_date,created_at,updated_at FROM bh_bumps WHERE user_id=? ORDER BY due_date IS NULL,due_date");
            $stmt->execute([$userId]);
            $bumps = $stmt->fetchAll();

            bh_hub_json(200, [
                'ok' => true,
                'user' => ['id' => (int)$user['id'], 'email' => $user['email'], 'role' => $user['role']],
                'children' => $children,
                'bumps' => $bumps,
                'csrf' => $_SESSION['bh_csrf'],
            ]);
        }

        $children = [];
        $stmt = $db->prepare("SELECT id,name,gender,photo_path,date_of_birth,nap_pattern,nap_morning_start,nap_morning_end,nap_afternoon_start,nap_afternoon_end,support_needs,created_at,updated_at FROM bh_children WHERE user_id=? ORDER BY date_of_birth IS NULL,date_of_birth,name");
        $stmt->execute([$userId]);
        $children = bh_hub_child_avatar_urls($stmt->fetchAll());
        foreach ($children as &$child) { $child['support_needs'] = json_decode((string)($child['support_needs'] ?? '[]'), true) ?: []; }
        unset($child);

        $bumps = [];
        $stmt = $db->prepare("SELECT id,nickname,photo_path,due_date,created_at,updated_at FROM bh_bumps WHERE user_id=? ORDER BY due_date IS NULL,due_date");
        $stmt->execute([$userId]);
        $bumps = $stmt->fetchAll();

        $saved = [];
        $stmt = $db->prepare("SELECT activity_id,created_at FROM bh_saved_activities WHERE user_id=? ORDER BY created_at DESC");
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll() as $row) $saved[] = (string)$row['activity_id'];

        $planner = [];
        $stmt = $db->prepare("SELECT activity_id,visited FROM bh_planner WHERE user_id=? ORDER BY created_at DESC");
        $stmt->execute([$userId]);
        foreach ($stmt->fetchAll() as $row) $planner[] = ['id' => (string)$row['activity_id'], 'visited' => (bool)$row['visited']];

        $bookings = [];
        try {
            $check = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('bh_booking_reservations','bh_booking_slots','bh_activities','bh_venues')");
            if ((int)$check->fetchColumn() === 4) {
                $stmt = $db->prepare(
                    "SELECT br.id,br.status,br.quantity,br.created_at,
                            bs.starts_at,bs.ends_at,bs.activity_id,bs.venue_id,
                            a.title,v.venue_name
                     FROM bh_booking_reservations br
                     INNER JOIN bh_booking_slots bs ON bs.id=br.slot_id
                     INNER JOIN bh_activities a ON a.id=bs.activity_id
                     LEFT JOIN bh_venues v ON v.id=bs.venue_id
                     WHERE br.user_id=?
                     ORDER BY bs.starts_at ASC,br.id ASC
                     LIMIT 20"
                );
                $stmt->execute([$userId]);
                $bookings = $stmt->fetchAll();
            }
        } catch (Throwable $ignored) {}

        bh_hub_json(200, [
            'ok' => true,
            'user' => ['id' => (int)$user['id'], 'email' => $user['email'], 'role' => $user['role']],
            'children' => $children,
            'bumps' => $bumps,
            'saved' => $saved,
            'planner' => $planner,
            'bookings' => $bookings,
            'csrf' => $_SESSION['bh_csrf'],
        ]);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        bh_hub_json(405, ['ok' => false, 'error' => 'method_not_allowed']);
    }

    // Avatar uploads use multipart/form-data, so handle them before JSON parsing.
    if (!empty($_POST['action']) && $_POST['action'] === 'upload_child_avatar') {
        if (empty($_FILES['avatar']) || !is_array($_FILES['avatar'])) {
            bh_hub_json(422, ['ok' => false, 'error' => 'avatar_required']);
        }
        $childId = (int)($_POST['id'] ?? 0);
        $csrfPost = (string)($_POST['csrf'] ?? '');
        if (!$childId || !hash_equals((string)($_SESSION['bh_csrf'] ?? ''), $csrfPost)) {
            bh_hub_json(403, ['ok' => false, 'error' => 'invalid_request']);
        }
        $stmt = $db->prepare("SELECT id FROM bh_children WHERE id=? AND user_id=? LIMIT 1");
        $stmt->execute([$childId, $userId]);
        if (!$stmt->fetch()) bh_hub_json(404, ['ok' => false, 'error' => 'child_not_found']);

        $file = $_FILES['avatar'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            bh_hub_json(422, ['ok' => false, 'error' => 'avatar_upload_failed']);
        }
        if ((int)($file['size'] ?? 0) > 5 * 1024 * 1024) {
            bh_hub_json(422, ['ok' => false, 'error' => 'avatar_too_large', 'message' => 'Please choose an image smaller than 5 MB.']);
        }
        $tmp = (string)$file['tmp_name'];
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
        if (!isset($allowed[$mime])) {
            bh_hub_json(422, ['ok' => false, 'error' => 'avatar_type_not_allowed', 'message' => 'Please upload a JPG, PNG or WebP image.']);
        }

        $dir = bh_hub_child_avatar_dir();
        // Fail closed if the deployment has not installed the directory access guard.
        if ($dir === null || !is_file($dir . '/.htaccess')) {
            bh_hub_json(503, ['ok' => false, 'error' => 'avatar_storage_unavailable']);
        }
        $filename = 'child-' . $childId . '-' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
        $destination = $dir . '/' . $filename;
        $storedPath = 'uploads/children/' . $filename;

        $db->beginTransaction();
        $moved = false;
        $commitAttempted = false;
        try {
            // Serialize replacements/deletion of the same owned child, even across sessions.
            $oldStmt = $db->prepare("SELECT photo_path FROM bh_children WHERE id=? AND user_id=? FOR UPDATE");
            $oldStmt->execute([$childId, $userId]);
            $row = $oldStmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $db->rollBack();
                bh_hub_json(404, ['ok' => false, 'error' => 'child_not_found']);
            }
            $oldPath = (string)($row['photo_path'] ?? '');
            if (file_exists($destination) || !move_uploaded_file($tmp, $destination)) {
                $db->rollBack();
                bh_hub_json(500, ['ok' => false, 'error' => 'avatar_upload_failed']);
            }
            $moved = true;
            $stmt = $db->prepare("UPDATE bh_children SET photo_path=? WHERE id=? AND user_id=?");
            $stmt->execute([$storedPath, $childId, $userId]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('Avatar update failed');
            $commitAttempted = true;
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            // If commit outcome is uncertain, retain the protected file for reconciliation.
            if ($moved && !$commitAttempted) bh_hub_child_avatar_cleanup($childId, $storedPath);
            throw $e;
        }

        $cleaned = bh_hub_child_avatar_cleanup($childId, $oldPath);
        bh_hub_json(200, ['ok' => true, 'photo_path' => '/api/my-hub.php?view=child_avatar&id=' . $childId,
            'photo_cleanup_pending' => !$cleaned]);
    }

    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) bh_hub_json(400, ['ok' => false, 'error' => 'invalid_json']);

    $csrf = (string)($body['csrf'] ?? '');
    if ($csrf === '' || !hash_equals((string)$_SESSION['bh_csrf'], $csrf)) {
        bh_hub_json(403, ['ok' => false, 'error' => 'csrf_invalid']);
    }

    $action = (string)($body['action'] ?? '');

    if ($action === 'set_saved') {
        $activityId = (int)($body['activity_id'] ?? 0);
        $savedState = !empty($body['saved']);
        if ($activityId < 1) bh_hub_json(422, ['ok' => false, 'error' => 'activity_required']);

        if ($savedState) {
            $stmt = $db->prepare("SELECT id FROM bh_activities WHERE id=? AND status='published' LIMIT 1");
            $stmt->execute([$activityId]);
            if (!$stmt->fetch()) bh_hub_json(404, ['ok' => false, 'error' => 'activity_not_found']);
            $stmt = $db->prepare("INSERT IGNORE INTO bh_saved_activities (user_id,activity_id) VALUES (?,?)");
            $stmt->execute([$userId, $activityId]);
        } else {
            $stmt = $db->prepare("DELETE FROM bh_saved_activities WHERE user_id=? AND activity_id=?");
            $stmt->execute([$userId, $activityId]);
        }
        bh_hub_json(200, ['ok' => true, 'saved' => $savedState]);
    }

    if ($action === 'sync_saved') {
        $saved = array_values(array_unique(array_filter(array_map('intval', (array)($body['saved'] ?? [])), static fn($id) => $id > 0)));
        $db->beginTransaction();
        if ($saved) {
            $placeholders = implode(',', array_fill(0, count($saved), '?'));
            $stmt = $db->prepare("SELECT id FROM bh_activities WHERE id IN ($placeholders) AND status='published'");
            $stmt->execute($saved);
            $valid = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        } else {
            $valid = [];
        }

        $db->prepare("DELETE FROM bh_saved_activities WHERE user_id=?")->execute([$userId]);
        if ($valid) {
            $stmt = $db->prepare("INSERT INTO bh_saved_activities (user_id,activity_id) VALUES (?,?)");
            foreach ($valid as $activityId) $stmt->execute([$userId, $activityId]);
        }
        $db->commit();
        bh_hub_json(200, ['ok' => true, 'saved' => array_map('strval', $valid)]);
    }

    if ($action === 'save_child') {
        $id = (int)($body['id'] ?? 0);
        $name = trim((string)($body['name'] ?? ''));
        $gender = trim((string)($body['gender'] ?? ''));
        $dob = trim((string)($body['date_of_birth'] ?? ''));
        $napPattern = (string)($body['nap_pattern'] ?? 'varies');
        $allowedSupport = ['step_free','mobility_space','accessible_toilet','quiet_space','small_group','settling_time','communication','carer_support'];
        $supportNeeds = array_values(array_intersect($allowedSupport, array_unique((array)($body['support_needs'] ?? []))));
        $supportJson = json_encode($supportNeeds, JSON_UNESCAPED_SLASHES);
        if (!in_array($napPattern, ['varies','none','one','two'], true)) $napPattern = 'varies';
        $napTimes = [];
        foreach (['nap_morning_start','nap_morning_end','nap_afternoon_start','nap_afternoon_end'] as $field) {
            $value = trim((string)($body[$field] ?? ''));
            if ($value !== '' && !preg_match('/^(?:[01]\\d|2[0-3]):[0-5]\\d$/', $value)) bh_hub_json(422, ['ok'=>false,'error'=>'invalid_nap_time','message'=>'Please enter valid nap times.']);
            $napTimes[$field] = $value !== '' ? $value : null;
        }
        if ($name === '') bh_hub_json(422, ['ok' => false, 'error' => 'child_name_required']);
        $dobValue = null;
        if ($dob !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $dob);
            if (!$d || $d->format('Y-m-d') !== $dob) bh_hub_json(422, ['ok' => false, 'error' => 'invalid_date_of_birth']);
            $dobValue = $dob;
        }
        if ($id > 0) {
            $stmt = $db->prepare("UPDATE bh_children SET name=?,gender=?,date_of_birth=?,nap_pattern=?,nap_morning_start=?,nap_morning_end=?,nap_afternoon_start=?,nap_afternoon_end=?,support_needs=? WHERE id=? AND user_id=?");
            $stmt->execute([$name,$gender ?: null,$dobValue,$napPattern,$napTimes['nap_morning_start'],$napTimes['nap_morning_end'],$napTimes['nap_afternoon_start'],$napTimes['nap_afternoon_end'],$supportJson,$id,$userId]);
            if (!$stmt->rowCount()) {
                $exists = $db->prepare("SELECT id FROM bh_children WHERE id=? AND user_id=? LIMIT 1");
                $exists->execute([$id,$userId]);
                if (!$exists->fetch()) bh_hub_json(404, ['ok' => false, 'error' => 'child_not_found']);
            }
        } else {
            $stmt = $db->prepare("INSERT INTO bh_children (user_id,name,gender,date_of_birth,nap_pattern,nap_morning_start,nap_morning_end,nap_afternoon_start,nap_afternoon_end,support_needs) VALUES (?,?,?,?,?,?,?,?,?,?)");
            $stmt->execute([$userId,$name,$gender ?: null,$dobValue,$napPattern,$napTimes['nap_morning_start'],$napTimes['nap_morning_end'],$napTimes['nap_afternoon_start'],$napTimes['nap_afternoon_end'],$supportJson]);
            $id = (int)$db->lastInsertId();
        }
        bh_hub_json(200, ['ok' => true, 'id' => $id]);
    }

    if ($action === 'delete_child') {
        $id = (int)($body['id'] ?? 0);
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("SELECT photo_path FROM bh_children WHERE id=? AND user_id=? FOR UPDATE");
            $stmt->execute([$id,$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $db->rollBack();
                bh_hub_json(404, ['ok' => false, 'error' => 'child_not_found']);
            }
            $stmt = $db->prepare("DELETE FROM bh_children WHERE id=? AND user_id=?");
            $stmt->execute([$id,$userId]);
            if ($stmt->rowCount() !== 1) throw new RuntimeException('Child deletion failed');
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        $cleaned = bh_hub_child_avatar_cleanup($id, (string)($row['photo_path'] ?? ''));
        bh_hub_json(200, ['ok' => true, 'photo_cleanup_pending' => !$cleaned]);
    }

    if ($action === 'save_bump') {
        $id = (int)($body['id'] ?? 0);
        $nickname = trim((string)($body['nickname'] ?? ''));
        $due = trim((string)($body['due_date'] ?? ''));
        $dueValue = null;
        if ($due !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $due);
            if (!$d || $d->format('Y-m-d') !== $due) bh_hub_json(422, ['ok' => false, 'error' => 'invalid_due_date']);
            $dueValue = $due;
        }
        if ($id > 0) {
            $stmt = $db->prepare("UPDATE bh_bumps SET nickname=?,due_date=? WHERE id=? AND user_id=?");
            $stmt->execute([$nickname ?: null,$dueValue,$id,$userId]);
            if (!$stmt->rowCount()) bh_hub_json(404, ['ok' => false, 'error' => 'bump_not_found']);
        } else {
            $stmt = $db->prepare("INSERT INTO bh_bumps (user_id,nickname,due_date) VALUES (?,?,?)");
            $stmt->execute([$userId,$nickname ?: null,$dueValue]);
            $id = (int)$db->lastInsertId();
        }
        bh_hub_json(200, ['ok' => true, 'id' => $id]);
    }

    if ($action === 'convert_bump_to_child') {
        $bumpId = (int)($body['id'] ?? 0);
        $name = trim((string)($body['name'] ?? ''));
        $gender = trim((string)($body['gender'] ?? ''));
        $dob = trim((string)($body['date_of_birth'] ?? date('Y-m-d')));
        if ($bumpId < 1) bh_hub_json(422, ['ok' => false, 'error' => 'bump_required']);
        if ($name === '') bh_hub_json(422, ['ok' => false, 'error' => 'child_name_required']);
        $d = DateTime::createFromFormat('Y-m-d', $dob);
        if (!$d || $d->format('Y-m-d') !== $dob) bh_hub_json(422, ['ok' => false, 'error' => 'invalid_date_of_birth']);

        $stmt = $db->prepare("SELECT id,nickname FROM bh_bumps WHERE id=? AND user_id=? LIMIT 1");
        $stmt->execute([$bumpId,$userId]);
        if (!$stmt->fetch()) bh_hub_json(404, ['ok' => false, 'error' => 'bump_not_found']);

        $db->beginTransaction();
        try {
            $stmt = $db->prepare("INSERT INTO bh_children (user_id,name,gender,date_of_birth) VALUES (?,?,?,?)");
            $stmt->execute([$userId,$name,$gender ?: null,$dob]);
            $childId = (int)$db->lastInsertId();
            $stmt = $db->prepare("DELETE FROM bh_bumps WHERE id=? AND user_id=?");
            $stmt->execute([$bumpId,$userId]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        bh_hub_json(200, ['ok' => true, 'id' => $childId]);
    }

    if ($action === 'delete_bump') {
        $id = (int)($body['id'] ?? 0);
        $stmt = $db->prepare("DELETE FROM bh_bumps WHERE id=? AND user_id=?");
        $stmt->execute([$id,$userId]);
        bh_hub_json(200, ['ok' => true]);
    }

    bh_hub_json(400, ['ok' => false, 'error' => 'unknown_action']);
} catch (Throwable $e) {
    // Exception messages can contain family data or database connection details.
    error_log('Bubba Hub My Hub API failed');
    bh_hub_json(500, ['ok' => false, 'error' => 'my_hub_error', 'message' => 'My Hub is temporarily unavailable. Please try again.']);
}
?>