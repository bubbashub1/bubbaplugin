<?php
declare(strict_types=1);

/** Canonicalise only the supported, same-site listing invitation destination. */
function bh_verify_claim_return($raw): string {
    if (!is_string($raw) || strlen($raw)>512) return '';
    $p=parse_url($raw);
    if (!is_array($p) || ($p['path']??'')!=='/claim-invitation.html' ||
        isset($p['scheme']) || isset($p['host']) || isset($p['port']) ||
        isset($p['user']) || isset($p['pass']) || isset($p['fragment'])) return '';
    parse_str((string)($p['query']??''),$query);
    $id=filter_var($query['activity_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $invite=$query['invite']??null;
    if ($id===false || !is_string($invite) || !preg_match('/\A[a-f0-9]{64}\z/',$invite)) return '';
    return '/claim-invitation.html?activity_id='.$id.'&invite='.$invite;
}

function bh_verify_parse_token($token): ?array {
    if (!is_string($token) || !preg_match('/\Av2\.([1-9][0-9]{0,18})\.([a-f0-9]{64})\z/',$token,$match)) return null;
    $id=filter_var($match[1],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    return $id===false?null:['id'=>$id,'secret'=>$match[2]];
}

/** No new schema: the opaque secret digest binds email and canonical claim context. */
function bh_verify_digest(string $secret,array $user,string $returnTo): string {
    return hash('sha256',"bh-email-verification-v2\0".$secret."\0".(string)$user['id']."\0".
        strtolower(trim((string)$user['email']))."\0".$returnTo);
}

function bh_verify_eligible($user): bool {
    return is_array($user) && (int)($user['id']??0)>0 && ($user['role']??'')==='leader' &&
        ($user['status']??'')==='active' && ($user['email_verified_at']??null)===null;
}

/** Caller must hold account lock (or have just inserted account) in this transaction. */
function bh_verify_issue_locked(PDO $db,array $user,string $returnTo): string {
    if (!$db->inTransaction() || !bh_verify_eligible($user)) throw new RuntimeException('Verification account unavailable');
    $secret=bin2hex(random_bytes(32));
    $db->prepare("UPDATE bh_email_verifications SET used_at=NOW() WHERE user_id=? AND used_at IS NULL")->execute([(int)$user['id']]);
    $db->prepare("INSERT INTO bh_email_verifications (user_id,token_hash,expires_at) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 24 HOUR))")
        ->execute([(int)$user['id'],bh_verify_digest($secret,$user,$returnTo)]);
    $token='v2.'.$db->lastInsertId().'.'.$secret;
    if (!bh_verify_parse_token($token)) throw new RuntimeException('Invalid verification selector');
    return $token;
}

/** Resend against the current locked account, not a stale email lookup. */
function bh_verify_resend(PDO $db,int $userId,?string $requestedEmail,string $returnTo): ?array {
    $db->beginTransaction();
    try {
        $q=$db->prepare("SELECT id,email,role,status,email_verified_at FROM bh_users WHERE id=? LIMIT 1 FOR UPDATE");
        $q->execute([$userId]);
        $user=$q->fetch(PDO::FETCH_ASSOC);
        if (!bh_verify_eligible($user) || ($requestedEmail!==null && strcasecmp($requestedEmail,(string)$user['email'])!==0)) {
            $db->rollBack();return null;
        }
        $token=bh_verify_issue_locked($db,$user,$returnTo);
        $db->commit();
        return ['token'=>$token,'email'=>(string)$user['email']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** GET preview only, never consumes or verifies an account. */
function bh_verify_preview(PDO $db,array $token,string $returnTo): bool {
    $q=$db->prepare("SELECT u.id,u.email,u.role,u.status,u.email_verified_at,v.token_hash
        FROM bh_email_verifications v JOIN bh_users u ON u.id=v.user_id
        WHERE v.id=? AND v.used_at IS NULL AND v.expires_at>NOW() LIMIT 1");
    $q->execute([$token['id']]);
    $user=$q->fetch(PDO::FETCH_ASSOC);
    return bh_verify_eligible($user) && hash_equals((string)$user['token_hash'],bh_verify_digest($token['secret'],$user,$returnTo));
}

/** Lock account first, token second; recompute proof from the current account. */
function bh_verify_redeem(PDO $db,array $token,string $returnTo): bool {
    $q=$db->prepare("SELECT user_id FROM bh_email_verifications WHERE id=? LIMIT 1");
    $q->execute([$token['id']]);
    $userId=(int)$q->fetchColumn();
    if ($userId<1) return false;
    $db->beginTransaction();
    try {
        $q=$db->prepare("SELECT id,email,role,status,email_verified_at FROM bh_users WHERE id=? LIMIT 1 FOR UPDATE");
        $q->execute([$userId]);$user=$q->fetch(PDO::FETCH_ASSOC);
        if (!bh_verify_eligible($user)) {$db->rollBack();return false;}
        $q=$db->prepare("SELECT token_hash FROM bh_email_verifications WHERE id=? AND user_id=? AND used_at IS NULL AND expires_at>NOW() LIMIT 1 FOR UPDATE");
        $q->execute([$token['id'],$userId]);$stored=$q->fetchColumn();
        if (!is_string($stored) || !hash_equals($stored,bh_verify_digest($token['secret'],$user,$returnTo))) {
            $db->rollBack();return false;
        }
        $q=$db->prepare("UPDATE bh_users SET email_verified_at=NOW() WHERE id=? AND role='leader' AND status='active' AND email_verified_at IS NULL");
        $q->execute([$userId]);
        if ($q->rowCount()!==1) {$db->rollBack();return false;}
        $db->prepare("UPDATE bh_email_verifications SET used_at=NOW() WHERE user_id=? AND used_at IS NULL")->execute([$userId]);
        $db->commit();return true;
    } catch(Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
