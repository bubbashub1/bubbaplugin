<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__.'/admin-session-guard.php';

function bh_test_user_response(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$_SESSION['bh_test_user_csrf'] ??= bin2hex(random_bytes(32));
if (!in_array($method,['GET','POST','DELETE'],true)) bh_test_user_response(405,['ok'=>false,'error'=>'method_not_allowed']);
if ($method !== 'GET') {
    if (!bh_admin_same_origin($_SERVER)) bh_test_user_response(403,['ok'=>false,'error'=>'origin_forbidden']);
    if (!bh_admin_json_request($_SERVER)) bh_test_user_response(415,['ok'=>false,'error'=>'json_required']);
    $body = json_decode((string)file_get_contents('php://input'),true);
    if (!is_array($body)) bh_test_user_response(422,['ok'=>false,'error'=>'invalid_body']);
    if (!bh_admin_valid_csrf($_SESSION['bh_test_user_csrf']??null,$body['csrf']??null)) bh_test_user_response(403,['ok'=>false,'error'=>'invalid_csrf']);
}
try {
    require __DIR__ . '/db.php';
    $db = bh_mysql();

    if ($method === 'GET') {
        $stmt = $db->query("SELECT id,email,role,status FROM bh_users WHERE email LIKE 'test+%@bubbahub.co.uk' ORDER BY id DESC");
        $users = [];
        foreach ($stmt->fetchAll() as $user) {
            $users[] = [
                'id'=>(int)$user['id'],
                'email'=>(string)$user['email'],
                'role'=>(string)$user['role'],
                'status'=>(string)$user['status']
            ];
        }
        bh_test_user_response(200, ['ok'=>true,'data'=>$users,'csrf'=>$_SESSION['bh_test_user_csrf']]);
    }

    if ($method === 'POST') {
        $requestedPassword = (string)($body['password'] ?? '');
        $role = strtolower(trim((string)($body['role'] ?? 'family')));
        if (!in_array($role, ['family', 'leader'], true)) {
            bh_test_user_response(422, ['ok'=>false,'error'=>'Test user role must be family or leader.']);
        }
        if ($requestedPassword !== '' && strlen($requestedPassword) < 8) {
            bh_test_user_response(422, ['ok'=>false,'error'=>'Password must be at least 8 characters.']);
        }

        $email = 'test+' . $role . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)) . '@bubbahub.co.uk';
        $password = $requestedPassword !== '' ? $requestedPassword : ('Test!' . bin2hex(random_bytes(5)));
        $stmt = $db->prepare("INSERT INTO bh_users (email,password_hash,role,status) VALUES (?,?,?,'active')");
        $stmt->execute([$email, password_hash($password, PASSWORD_DEFAULT), $role]);
        $id = (int)$db->lastInsertId();

        bh_test_user_response(201, [
            'ok'=>true,
            'user'=>['id'=>$id,'email'=>$email,'role'=>$role,'status'=>'active'],
            'password'=>$password,
            'message'=>'Test ' . $role . ' account created. Save the password now; it is only shown once.'
        ]);
    }

    if ($method === 'DELETE') {
        $id = filter_var($body['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id < 1) bh_test_user_response(422, ['ok'=>false,'error'=>'A test user ID is required.']);

        // Email prefix alone is not proof of a test account. Only recognise
        // the exact generated address format and matching account role.
        $db->beginTransaction();
        $check = $db->prepare("SELECT id,email,role FROM bh_users WHERE id=? FOR UPDATE");
        $check->execute([$id]);
        $user = $check->fetch();
        if (!$user || !in_array($user['role'], ['family','leader'],true) ||
            !preg_match('/^test\\+' . $user['role'] . '-[0-9]{14}-[a-f0-9]{6}@bubbahub\\.co\\.uk$/D', $user['email'])) {
            $db->rollBack();bh_test_user_response(404, ['ok'=>false,'error'=>'Test account not recognised; manual review required.']);
        }
        // Never remove linked records automatically; the retention review owns that.
        $refs=$db->query("SELECT TABLE_NAME,COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME IN ('user_id','leader_user_id','created_by_user_id','owner_user_id','organiser_user_id')")->fetchAll(PDO::FETCH_ASSOC);
        foreach($refs as $ref){
            $table=(string)$ref['TABLE_NAME'];$col=(string)$ref['COLUMN_NAME'];
            if(!preg_match('/^[a-zA-Z0-9_]+$/',$table)||!preg_match('/^[a-zA-Z0-9_]+$/',$col))throw new RuntimeException('Invalid schema metadata');
            if($table==='bh_users')continue;
            $q=$db->prepare("SELECT 1 FROM `$table` WHERE `$col`=? LIMIT 1");$q->execute([$id]);
            if($q->fetchColumn()){$db->rollBack();bh_test_user_response(409,['ok'=>false,'error'=>'Linked records prevent deletion; retention review required.']);}
        }
        // Unknown foreign-key dependencies must be reviewed, not cascaded.
        $fk=$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='bh_users' AND REFERENCED_COLUMN_NAME='id'");
        if((int)$fk->fetchColumn()>0){$db->rollBack();bh_test_user_response(409,['ok'=>false,'error'=>'Foreign-key review required before deletion.']);}
        $stmt = $db->prepare("DELETE FROM bh_users WHERE id=? AND email=? AND role=?");
        $stmt->execute([$id,$user['email'],$user['role']]);
        if($stmt->rowCount()!==1)throw new RuntimeException('Test account deletion not confirmed');
        $db->commit();
        bh_test_user_response(200, ['ok'=>true,'message'=>'Test user deleted.']);
    }

    bh_test_user_response(405, ['ok'=>false,'error'=>'Method not allowed.']);
} catch (Throwable $e) {
    if(isset($db)&&$db instanceof PDO&&$db->inTransaction())$db->rollBack();
    error_log('Admin test account operation failed');
    bh_test_user_response(500, ['ok'=>false,'error'=>'test_user_operation_failed']);
}
?>