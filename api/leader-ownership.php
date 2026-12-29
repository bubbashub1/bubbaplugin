<?php
declare(strict_types=1);

// Cookie-authenticated leader changes require an HTTPS same-origin request.
// Origin wins over Referer; missing provenance and sibling origins fail closed.
function bh_leader_same_origin(array $server): bool {
    $host = (string)($server['HTTP_HOST'] ?? '');
    $origin = (string)($server['HTTP_ORIGIN'] ?? '');
    $source = $origin !== '' ? $origin : (string)($server['HTTP_REFERER'] ?? '');
    $site = strtolower((string)($server['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($host === '' || $source === '' || ($site !== '' && !in_array($site, ['same-origin','none'], true))) return false;
    $target = parse_url('https://' . $host);
    $from = parse_url($source);
    if (!is_array($target) || !is_array($from) || empty($target['host']) || empty($from['host']) ||
        isset($target['user'], $target['pass']) || isset($target['user']) || isset($target['path']) ||
        isset($target['query']) || isset($target['fragment']) || isset($from['user']) || isset($from['pass']) ||
        strtolower((string)($from['scheme'] ?? '')) !== 'https') return false;
    if ($origin !== '' && (isset($from['path']) || isset($from['query']) || isset($from['fragment']))) return false;
    return strtolower($target['host']) === strtolower($from['host']) &&
        (int)($target['port'] ?? 443) === (int)($from['port'] ?? 443);
}

// An explicit, unambiguous server-side account link is required. Contact email
// is not an identity/ownership credential. Do not select an arbitrary match.
function bh_leader_linked_organiser(PDO $db, int $userId): ?array {
    if ($userId < 1) return null;
    $q = $db->prepare('SELECT * FROM bh_organisers WHERE user_id=? LIMIT 2');
    $q->execute([$userId]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    return count($rows) === 1 && ($rows[0]['status'] ?? '') !== 'suspended' ? $rows[0] : null;
}

function bh_leader_activity_owned(PDO $db, int $organiserId, int $activityId, bool $lock = false): bool {
    if ($organiserId < 1 || $activityId < 1) return false;
    $q = $db->prepare("SELECT id FROM bh_activities WHERE id=? AND organiser_id=? AND status<>'archived' LIMIT 1" . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([$activityId, $organiserId]);
    return (bool)$q->fetchColumn();
}

function bh_leader_is_pro(PDO $db, array $org, int $userId): bool {
    foreach (['plan','membership_plan','membership_tier','subscription_plan','tier'] as $column) {
        if (array_key_exists($column, $org)) {
            if (in_array(strtolower(trim((string)$org[$column])), ['pro','premium','ultimate'], true)) return true;
            break;
        }
    }
    try {
        $q = $db->prepare("SELECT COUNT(*) FROM bh_user_subscriptions WHERE user_id=? AND plan='leader_pro' AND status IN ('active','trialing') AND (expires_at IS NULL OR expires_at>UTC_TIMESTAMP())");
        $q->execute([$userId]);
        if ((int)$q->fetchColumn() > 0) return true;
    } catch (Throwable $ignored) {}
    try {
        $q = $db->prepare('SELECT active FROM bh_admin_leader_promotions WHERE leader_user_id=? LIMIT 1');
        $q->execute([$userId]);
        if ((int)$q->fetchColumn() === 1) return true;
    } catch (Throwable $ignored) {}
    return false;
}

// Serialize FAQ creates for the same organiser, check ownership inside the
// transaction and apply the same allowance in both current and legacy APIs.
function bh_leader_write_faq(PDO $db, int $userId, int $organiserId, bool $isPro, int $id,
    ?int $activityId, string $question, string $answer, string $status, int $sort): array {
    $deny = static function (int $status, string $error) use ($db): array {
        $db->rollBack();
        return ['status'=>$status,'error'=>$error];
    };
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT * FROM bh_organisers WHERE id=? AND user_id=? FOR UPDATE');
        $q->execute([$organiserId, $userId]);
        $org = $q->fetch(PDO::FETCH_ASSOC);
        if (!$org || ($org['status'] ?? '') === 'suspended') return $deny(403, 'organiser_required');
        if ($activityId !== null && !bh_leader_activity_owned($db, $organiserId, $activityId, true)) {
            return $deny(404, 'activity_not_found');
        }
        if ($id > 0) {
            $q = $db->prepare("SELECT id FROM bh_leader_faqs WHERE id=? AND organiser_id=? AND status<>'archived' FOR UPDATE");
            $q->execute([$id, $organiserId]);
            if (!$q->fetchColumn()) return $deny(404, 'faq_not_found');
            $q = $db->prepare("UPDATE bh_leader_faqs SET question=?,answer=?,status=?,activity_id=?,sort_order=? WHERE id=? AND organiser_id=? AND status<>'archived'");
            $q->execute([$question,$answer,$status,$activityId,$sort,$id,$organiserId]);
        } else {
            if (!$isPro) {
                $q = $db->prepare("SELECT COUNT(*) FROM bh_leader_faqs WHERE organiser_id=? AND status<>'archived'");
                $q->execute([$organiserId]);
                if ((int)$q->fetchColumn() >= 5) return $deny(403, 'faq_limit_reached');
            }
            $q = $db->prepare('INSERT INTO bh_leader_faqs (organiser_id,activity_id,question,answer,status,sort_order) VALUES (?,?,?,?,?,?)');
            $q->execute([$organiserId,$activityId,$question,$answer,$status,$sort]);
            $id = (int)$db->lastInsertId();
        }
        $db->commit();
        return ['status'=>200,'id'=>$id];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
