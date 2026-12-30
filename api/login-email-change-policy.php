<?php
declare(strict_types=1);
require_once __DIR__.'/user-session-policy.php';

function bh_ec_email($value): string {
    if (!is_string($value)) return '';
    $v=strtolower(trim($value));
    return strlen($v)<=190 && filter_var($v,FILTER_VALIDATE_EMAIL)?$v:'';
}
function bh_ec_parse($token): ?array {
    if (!is_string($token) || !preg_match('/\A([a-f0-9]{32})\.(old|new)\.([a-f0-9]{64})\z/',$token,$m)) return null;
    return ['request'=>$m[1],'side'=>$m[2],'secret'=>$m[3]];
}
function bh_ec_table(PDO $db,string $name): bool {
    $q=$db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
    $q->execute([$name]);return (int)$q->fetchColumn()===1;
}
function bh_ec_column(PDO $db,string $table,string $column): bool {
    $q=$db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $q->execute([$table,$column]);return (int)$q->fetchColumn()===1;
}
function bh_ec_unique_email(PDO $db): bool {
    $q=$db->query("SELECT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bh_users' AND NON_UNIQUE=0 GROUP BY INDEX_NAME HAVING COUNT(*)=1 AND MAX(COLUMN_NAME)='email' AND MAX(COALESCE(SUB_PART,0))=0");
    return (bool)$q->fetchColumn();
}
/** Fail closed on legacy linkage, unsupported account types and social identities. */
function bh_ec_eligible(PDO $db,array $u,string $next): bool {
    if (($u['status']??'')!=='active'||!in_array($u['role']??'',['leader','family'],true)||bh_ec_email($u['email']??null)===''||$next===''||strcasecmp($next,$u['email'])===0) return false;
    if (!bh_ec_unique_email($db)||!bh_ec_column($db,'bh_users','email_verified_at')) return false;
    $id=(int)$u['id'];
    $q=$db->prepare("SELECT id FROM bh_users WHERE LOWER(email)=LOWER(?) AND id<>? LIMIT 1");$q->execute([$next,$id]);if($q->fetchColumn())return false;
    if (bh_ec_table($db,'bh_social_accounts')) {
        $q=$db->prepare("SELECT 1 FROM bh_social_accounts WHERE user_id=? OR LOWER(email)=LOWER(?) LIMIT 1");
        $q->execute([$id,$next]);if($q->fetchColumn())return false;
    }
    if (!bh_ec_table($db,'bh_organisers')||!bh_ec_column($db,'bh_organisers','email')) return false;
    $linked=bh_ec_column($db,'bh_organisers','user_id');
    if ($u['role']==='leader') {
        if (!$linked) return false;
        $q=$db->prepare("SELECT id FROM bh_organisers WHERE user_id=? LIMIT 1");$q->execute([$id]);if(!$q->fetchColumn())return false;
    }
    // No email-based ownership inference, or adoption of another organiser's contact address.
    $q=$db->prepare("SELECT ".($linked?"user_id":"NULL AS user_id")." FROM bh_organisers WHERE LOWER(email)=LOWER(?) OR LOWER(email)=LOWER(?)");
    $q->execute([$u['email'],$next]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row) if((int)($row['user_id']??0)!==$id)return false;
    return true;
}
function bh_ec_locked_user(PDO $db,int $id): ?array {
    $q=$db->prepare("SELECT id,email,password_hash,role,status FROM bh_users WHERE id=? LIMIT 1 FOR UPDATE");
    $q->execute([$id]);$u=$q->fetch(PDO::FETCH_ASSOC);return is_array($u)?$u:null;
}
function bh_ec_issue(PDO $db,array $session,string $next,string $password): ?array {
    $db->beginTransaction();
    try {
        $u=bh_ec_locked_user($db,(int)($session['bh_user_id']??0));
        if (!bh_customer_session_matches($session,$u)||!password_verify($password,(string)$u['password_hash'])||!bh_ec_eligible($db,$u,$next)) {
            $db->rollBack();return null;
        }
        $id=bin2hex(random_bytes(16));$old=bin2hex(random_bytes(32));$new=bin2hex(random_bytes(32));
        $db->prepare("DELETE FROM bh_login_email_changes WHERE user_id=?")->execute([(int)$u['id']]);
        $db->prepare("INSERT INTO bh_login_email_changes(request_id,user_id,old_email,new_email,account_proof,old_token_hash,new_token_hash,expires_at) VALUES (?,?,?,?,?,?,?,DATE_ADD(NOW(),INTERVAL 30 MINUTE))")
          ->execute([$id,(int)$u['id'],$u['email'],$next,bh_customer_account_proof($u),hash('sha256',$old),hash('sha256',$new)]);
        $db->commit();
        return ['id'=>$id,'old_email'=>$u['email'],'new_email'=>$next,'old_token'=>$id.'.old.'.$old,'new_token'=>$id.'.new.'.$new];
    } catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
/** Both independent proofs required. Account row is always locked before pending row. */
function bh_ec_confirm(PDO $db,array $token): string {
    $q=$db->prepare("SELECT user_id FROM bh_login_email_changes WHERE request_id=?");$q->execute([$token['request']]);$id=(int)$q->fetchColumn();
    if($id<1)return 'invalid';
    $db->beginTransaction();
    try {
        $u=bh_ec_locked_user($db,$id);
        $q=$db->prepare("SELECT * FROM bh_login_email_changes WHERE request_id=? AND user_id=? AND expires_at>NOW() LIMIT 1 FOR UPDATE");
        $q->execute([$token['request'],$id]);$p=$q->fetch(PDO::FETCH_ASSOC);
        if(!$u||!$p||!hash_equals((string)$p['account_proof'],bh_customer_account_proof($u))||!bh_ec_eligible($db,$u,(string)$p['new_email'])) {
            $db->rollBack();return 'invalid';
        }
        $side=$token['side'];
        if(!in_array($side,['old','new'],true)||$p[$side.'_confirmed_at']!==null||!hash_equals((string)$p[$side.'_token_hash'],hash('sha256',$token['secret']))) {
            $db->rollBack();return 'invalid';
        }
        $db->prepare("UPDATE bh_login_email_changes SET ".$side."_confirmed_at=NOW() WHERE request_id=?")->execute([$p['request_id']]);
        $other=$side==='old'?'new':'old';
        if($p[$other.'_confirmed_at']===null){$db->commit();return 'waiting';}
        // The unique email index is the final concurrent-change safeguard.
        $q=$db->prepare("UPDATE bh_users SET email=?,email_verified_at=NOW() WHERE id=? AND status='active'");
        $q->execute([$p['new_email'],$id]);if($q->rowCount()!==1)throw new RuntimeException('Email not updated');
        foreach(['bh_password_resets','bh_email_verifications','bh_account_activation_tokens'] as $table) {
            if(bh_ec_table($db,$table))$db->prepare("UPDATE `$table` SET used_at=NOW() WHERE user_id=? AND used_at IS NULL")->execute([$id]);
        }
        $db->prepare("DELETE FROM bh_login_email_changes WHERE request_id=?")->execute([$p['request_id']]);
        $db->commit();return 'complete';
    } catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        if($e instanceof PDOException && (string)$e->getCode()==='23000')return 'invalid';
        throw $e;
    }
}
