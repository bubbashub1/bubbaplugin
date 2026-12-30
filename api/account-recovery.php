<?php
declare(strict_types=1);

/**
 * Password reset policy. Keep the existing bh_password_resets schema.
 * v2 links carry a row selector and 256-bit random secret. The stored digest
 * binds that secret to the account's current email AND password hash.
 * A selector is not authorisation; legacy unbound links require a fresh request.
 */
function bh_reset_parse_token($token): ?array {
    if (!is_string($token) || !preg_match('/\Av2\.([1-9][0-9]{0,18})\.([a-f0-9]{64})\z/', $token, $match)) return null;
    $id = filter_var($match[1], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    return $id === false ? null : ['id'=>$id,'secret'=>$match[2]];
}

function bh_reset_digest(string $secret, array $user): string {
    return hash('sha256', "bh-password-reset-v2\0".$secret."\0".(string)$user['id']."\0".
        strtolower(trim((string)$user['email']))."\0".(string)($user['password_hash'] ?? ''));
}

/** Serialise issuing and redeeming on the account row, always locked first. */
function bh_reset_issue(PDO $db, string $email): ?array {
    $db->beginTransaction();
    try {
        $q = $db->prepare("SELECT id,email,password_hash,status FROM bh_users WHERE email=? LIMIT 1 FOR UPDATE");
        $q->execute([$email]);
        $user = $q->fetch(PDO::FETCH_ASSOC);
        if (!$user || $user['status'] !== 'active' || strcasecmp((string)$user['email'],$email)!==0) {
            $db->rollBack();
            return null;
        }

        $secret = bin2hex(random_bytes(32));
        $db->prepare("UPDATE bh_password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL")->execute([(int)$user['id']]);
        $db->prepare("INSERT INTO bh_password_resets (user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(), INTERVAL 1 HOUR))")
            ->execute([(int)$user['id'],bh_reset_digest($secret,$user)]);
        $id = $db->lastInsertId();
        $token = 'v2.'.$id.'.'.$secret;
        if (!bh_reset_parse_token($token)) throw new RuntimeException('Invalid reset selector');
        $db->commit();
        return ['token'=>$token,'email'=>(string)$user['email']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Return the changed account ID, or null for an invalid/expired/replayed link. */
function bh_reset_redeem(PDO $db, array $token, string $newPasswordHash): ?int {
    // Nonlocking selector lookup. Authorisation happens only after both rows
    // have been re-read under locks, in the same order as issuance.
    $q = $db->prepare("SELECT user_id FROM bh_password_resets WHERE id=? LIMIT 1");
    $q->execute([$token['id']]);
    $userId = (int)$q->fetchColumn();
    if ($userId < 1) return null;

    $db->beginTransaction();
    try {
        $q = $db->prepare("SELECT id,email,password_hash,status FROM bh_users WHERE id=? LIMIT 1 FOR UPDATE");
        $q->execute([$userId]);
        $user = $q->fetch(PDO::FETCH_ASSOC);
        if (!$user || $user['status'] !== 'active') {
            $db->rollBack();
            return null;
        }

        $q = $db->prepare("SELECT token_hash FROM bh_password_resets WHERE id=? AND user_id=? AND used_at IS NULL AND expires_at>NOW() LIMIT 1 FOR UPDATE");
        $q->execute([$token['id'],$userId]);
        $digest = $q->fetchColumn();
        if (!is_string($digest) || !hash_equals($digest,bh_reset_digest($token['secret'],$user))) {
            $db->rollBack();
            return null;
        }

        $q = $db->prepare("UPDATE bh_users SET password_hash=? WHERE id=? AND status='active'");
        $q->execute([$newPasswordHash,$userId]);
        if ($q->rowCount() !== 1) {
            $db->rollBack();
            return null;
        }

        $db->prepare("UPDATE bh_password_resets SET used_at=NOW() WHERE user_id=? AND used_at IS NULL")->execute([$userId]);
        $db->commit();
        return $userId;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
