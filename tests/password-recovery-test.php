<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../api/account-recovery.php';

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
$sample='v2.1.'.str_repeat('a',64);
check(bh_reset_parse_token($sample)===['id'=>1,'secret'=>str_repeat('a',64)],'v2 selector and secret parsed');
foreach ([null,[],str_repeat('a',64),'v2.0.'.str_repeat('a',64),'v2.9999999999999999999.'.str_repeat('a',64),$sample."\n","v2.1.invalid"] as $bad) {
    check(bh_reset_parse_token($bad)===null,'reject malformed or legacy token');
}

// Disposable, loopback-only CI MySQL. No app config, production connection,
// customer data or persistent tables are used.
$db = new PDO('mysql:host=127.0.0.1;port=3306;dbname=bh_recovery_test;charset=utf8mb4','recovery_test','recovery_test_only',[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false,
]);
$db->exec("CREATE TEMPORARY TABLE bh_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NULL,
    status VARCHAR(20) NOT NULL
) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE bh_password_resets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    KEY idx_password_reset_user(user_id)
) ENGINE=InnoDB");
$original=password_hash('original password',PASSWORD_DEFAULT);
$new=password_hash('new password',PASSWORD_DEFAULT);
$db->prepare("INSERT INTO bh_users(email,password_hash,status) VALUES (?,?,'active')")->execute(['family@example.test',$original]);
$db->prepare("INSERT INTO bh_users(email,password_hash,status) VALUES (?,?,'active')")->execute(['other@example.test',$original]);
$email='family@example.test';
check(bh_reset_issue($db,'unknown@example.test')===null,'unknown account receives no token');
$first=bh_reset_parse_token(bh_reset_issue($db,$email)['token']);
$second=bh_reset_parse_token(bh_reset_issue($db,$email)['token']);
check($first!==null && $second!==null && $first['id']!==$second['id'],'new request replaces existing link');
check(bh_reset_redeem($db,$first,$new)===null,'superseded link rejected');
$other=bh_reset_parse_token(bh_reset_issue($db,'other@example.test')['token']);
check(bh_reset_redeem($db,['id'=>$other['id'],'secret'=>$second['secret']],$new)===null,'selector cannot redirect reset to another account');
check(bh_reset_redeem($db,['id'=>$second['id'],'secret'=>str_repeat('0',64)],$new)===null,'wrong secret rejected');
$stored=$db->query("SELECT token_hash FROM bh_password_resets WHERE id=".(int)$second['id'])->fetchColumn();
check($stored!==$second['secret'] && strlen($stored)===64,'only digest stored');
$db->exec("UPDATE bh_users SET email='changed@example.test' WHERE id=1");
check(bh_reset_redeem($db,$second,$new)===null,'old email link rejected after address changes');
$db->exec("UPDATE bh_users SET status='inactive' WHERE id=1");
check(bh_reset_issue($db,'changed@example.test')===null,'inactive account cannot request token');
$db->exec("UPDATE bh_users SET status='active' WHERE id=1");
$email='changed@example.test';
$issued=bh_reset_parse_token(bh_reset_issue($db,$email)['token']);
$db->prepare("UPDATE bh_users SET password_hash=? WHERE id=1")->execute([$new]);
check(bh_reset_redeem($db,$issued,$original)===null,'credential change invalidates earlier link');
$issued=bh_reset_parse_token(bh_reset_issue($db,$email)['token']);
$db->exec("UPDATE bh_password_resets SET expires_at=NOW() WHERE id=".(int)$issued['id']);
check(bh_reset_redeem($db,$issued,$original)===null,'expired link rejected');
$issued=bh_reset_parse_token(bh_reset_issue($db,$email)['token']);
$db->exec("UPDATE bh_users SET status='inactive' WHERE id=1");
check(bh_reset_redeem($db,$issued,$original)===null,'inactive account cannot redeem token');
$db->exec("UPDATE bh_users SET status='active' WHERE id=1");
$issued=bh_reset_parse_token(bh_reset_issue($db,$email)['token']);
$replacement=password_hash('final password',PASSWORD_DEFAULT);
check(bh_reset_redeem($db,$issued,$replacement)===1,'valid link updates password');
check(password_verify('final password',(string)$db->query("SELECT password_hash FROM bh_users WHERE id=1")->fetchColumn()),'new password persisted');
check(bh_reset_redeem($db,$issued,$original)===null,'consumed link rejected');
check((int)$db->query("SELECT COUNT(*) FROM bh_password_resets WHERE user_id=1 AND used_at IS NULL")->fetchColumn()===0,'all outstanding links consumed');
check($db->query("SELECT password_hash FROM bh_users WHERE id=2")->fetchColumn()===$original,'other user unchanged');
