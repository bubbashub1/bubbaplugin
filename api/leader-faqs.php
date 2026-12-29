<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
require_once __DIR__.'/leader-ownership.php';
function bh_faq_json(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data);
    exit;
}
try {
    if (!in_array($_SERVER['REQUEST_METHOD'], ['GET','POST'], true)) bh_faq_json(405, ['ok'=>false,'error'=>'method_not_allowed']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !bh_leader_same_origin($_SERVER)) bh_faq_json(403, ['ok'=>false,'error'=>'cross_origin_request_blocked']);
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('BUBBAHUBSESSID');
        session_start();
    }
    $userId = (int)($_SESSION['bh_user_id'] ?? 0);
    if ($userId < 1) bh_faq_json(401, ['ok'=>false,'error'=>'login_required']);
    require_once __DIR__.'/db.php';
    $db = bh_mysql();
    $q = $db->prepare('SELECT role,status FROM bh_users WHERE id=? LIMIT 1');
    $q->execute([$userId]);
    $user = $q->fetch();
    if (!$user || $user['role'] !== 'leader' || $user['status'] !== 'active') bh_faq_json(403, ['ok'=>false,'error'=>'leader_role_required']);
    $org = bh_leader_linked_organiser($db,$userId);
    if (!$org) bh_faq_json(403, ['ok'=>false,'error'=>'organiser_required']);
    $organiserId = (int)$org['id'];
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $stmt = $db->prepare("SELECT id,activity_id,question,answer,status,sort_order FROM bh_leader_faqs WHERE organiser_id=? AND status<>'archived' ORDER BY sort_order,id");
        $stmt->execute([$organiserId]);
        bh_faq_json(200, ['ok'=>true,'faqs'=>$stmt->fetchAll()]);
    }
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) bh_faq_json(400, ['ok'=>false,'error'=>'invalid_json']);
    $question = trim((string)($body['question'] ?? ''));
    $answer = trim((string)($body['answer'] ?? ''));
    $rawActivity = $body['activity_id'] ?? null;
    $activityId = null;
    if ($rawActivity !== null && $rawActivity !== '' && $rawActivity !== 0 && $rawActivity !== '0') {
        $activityId = filter_var($rawActivity,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($activityId === false) bh_faq_json(422, ['ok'=>false,'error'=>'invalid_activity']);
    }
    if ($question === '' || $answer === '') bh_faq_json(422, ['ok'=>false,'error'=>'question_and_answer_required']);
    $result = bh_leader_write_faq($db,$userId,$organiserId,bh_leader_is_pro($db,$org,$userId),0,$activityId,$question,$answer,'draft',0);
    if (isset($result['error'])) bh_faq_json($result['status'],['ok'=>false,'error'=>$result['error']]);
    bh_faq_json(201, ['ok'=>true,'faq_id'=>$result['id']]);
} catch (Throwable $e) {
    error_log('BH leader FAQ API failed');
    bh_faq_json(500, ['ok'=>false,'error'=>'faq_service_unavailable']);
}
