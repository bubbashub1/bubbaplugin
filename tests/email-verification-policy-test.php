<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../api/email-verification-policy.php';
function verify_check(bool $condition,string $label):void {
    if (!$condition) throw new RuntimeException($label);
    echo "PASS: $label\n";
}
$claim='/claim-invitation.html?activity_id=42&invite='.str_repeat('a',64);
verify_check(bh_verify_claim_return($claim)===$claim,'valid claim return preserved');
foreach (['https://outside.example'.$claim,'//outside.example'.$claim,$claim.'#fragment','/admin.html', '/claim-invitation.html?activity_id=0&invite='.str_repeat('a',64),'/claim-invitation.html?activity_id=4&invite[]=bad',[],null] as $bad) {
    verify_check(bh_verify_claim_return($bad)==='','unsafe return excluded');
}
verify_check(bh_verify_parse_token(str_repeat('a',64))===null,'old unbound token rejected');
verify_check(bh_verify_parse_token('v2.9999999999999999999.'.str_repeat('a',64))===null,'out-of-range selector rejected');
$db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=bh_recovery_test;charset=utf8mb4','recovery_test','recovery_test_only',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
]);
$db->exec("CREATE TEMPORARY TABLE bh_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190) NOT NULL UNIQUE,
    role VARCHAR(20) NOT NULL,status VARCHAR(20) NOT NULL,email_verified_at DATETIME NULL
) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE bh_email_verifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,expires_at DATETIME NOT NULL,used_at DATETIME NULL,
    KEY idx_email_verification_user(user_id)
) ENGINE=InnoDB");
$db->exec("INSERT INTO bh_users(email,role,status) VALUES ('leader@example.test','leader','active'),('other@example.test','leader','active'),('family@example.test','family','active')");
$first=bh_verify_parse_token(bh_verify_resend($db,1,'leader@example.test',$claim)['token']);
verify_check(bh_verify_preview($db,$first,$claim),'previews valid link');
verify_check($db->query("SELECT email_verified_at FROM bh_users WHERE id=1")->fetchColumn()===null,'GET preview does not verify email');
verify_check(bh_verify_preview($db,$first,'')===false,'claim context cannot be removed or changed');
verify_check(bh_verify_redeem($db,$first,'')===false,'wrong context does not confirm account');
verify_check(bh_verify_resend($db,1,'wrong@example.test',$claim)===null,'resend refuses stale email lookup');
verify_check(bh_verify_resend($db,3,'family@example.test','')===null,'unrelated role cannot use leader verification');
$second=bh_verify_parse_token(bh_verify_resend($db,1,'leader@example.test',$claim)['token']);
verify_check(!bh_verify_preview($db,$first,$claim) && !bh_verify_redeem($db,$first,$claim),'replaced link denied');
$other=bh_verify_parse_token(bh_verify_resend($db,2,'other@example.test','')['token']);
verify_check(!bh_verify_redeem($db,['id'=>$other['id'],'secret'=>$second['secret']],'') ,'selector cannot target different account');
$db->exec("UPDATE bh_users SET email='changed@example.test' WHERE id=1");
verify_check(!bh_verify_preview($db,$second,$claim) && !bh_verify_redeem($db,$second,$claim),'old email link denied');
$third=bh_verify_parse_token(bh_verify_resend($db,1,'changed@example.test',$claim)['token']);
$db->exec("UPDATE bh_email_verifications SET expires_at=NOW() WHERE id=".(int)$third['id']);
verify_check(!bh_verify_preview($db,$third,$claim)&&!bh_verify_redeem($db,$third,$claim),'expired at exact boundary');
$fourth=bh_verify_parse_token(bh_verify_resend($db,1,'changed@example.test',$claim)['token']);
$db->exec("UPDATE bh_users SET status='inactive' WHERE id=1");
verify_check(!bh_verify_preview($db,$fourth,$claim)&&!bh_verify_redeem($db,$fourth,$claim),'inactive account rejected');
$db->exec("UPDATE bh_users SET status='active' WHERE id=1");
$fifth=bh_verify_parse_token(bh_verify_resend($db,1,'changed@example.test',$claim)['token']);
verify_check(bh_verify_redeem($db,$fifth,$claim),'valid token confirms bound account');
verify_check(is_string($db->query("SELECT email_verified_at FROM bh_users WHERE id=1")->fetchColumn()),'verification timestamp persisted');
verify_check(!bh_verify_redeem($db,$fifth,$claim),'replay denied');
verify_check(bh_verify_resend($db,1,'changed@example.test',$claim)===null,'verified account cannot issue further link');
verify_check($db->query("SELECT email_verified_at FROM bh_users WHERE id=2")->fetchColumn()===null,'other account unchanged');
verify_check((int)$db->query("SELECT COUNT(*) FROM bh_email_verifications WHERE user_id=1 AND used_at IS NULL")->fetchColumn()===0,'all outstanding links consumed');

// Registration path issues inside existing transaction; roll back both rows.
$db->beginTransaction();
$db->exec("INSERT INTO bh_users(email,role,status) VALUES ('new@example.test','leader','active')");
$id=(int)$db->lastInsertId();
$registration=bh_verify_parse_token(bh_verify_issue_locked($db,['id'=>$id,'email'=>'new@example.test','role'=>'leader','status'=>'active','email_verified_at'=>null],$claim));
$db->rollBack();
verify_check(!bh_verify_preview($db,$registration,$claim),'registration rollback leaves no usable token');
