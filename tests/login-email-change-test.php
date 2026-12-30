<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../api/login-email-change-policy.php';
function ec_check(bool $result,string $label):void{if(!$result)throw new RuntimeException($label);echo "PASS: $label\n";}
$db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=bh_recovery_test;charset=utf8mb4','recovery_test','recovery_test_only',[
 PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
]);
$tables=[];
function ec_create(PDO $db,string $name,string $sql,array &$tables):void{
 if(bh_ec_table($db,$name))throw new RuntimeException('Unexpected pre-existing test table');
 $db->exec($sql);$tables[]=$name;
}
try{
 ec_create($db,'bh_users',"CREATE TABLE bh_users(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190) NOT NULL UNIQUE,password_hash VARCHAR(255),status VARCHAR(20),role VARCHAR(20),email_verified_at DATETIME NULL) ENGINE=InnoDB",$tables);
 ec_create($db,'bh_organisers',"CREATE TABLE bh_organisers(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NULL,email VARCHAR(190)) ENGINE=InnoDB",$tables);
 ec_create($db,'bh_social_accounts',"CREATE TABLE bh_social_accounts(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED,email VARCHAR(190)) ENGINE=InnoDB",$tables);
 ec_create($db,'bh_login_email_changes',file_get_contents(__DIR__.'/../database/migrations/20261230_login_email_changes.sql'),$tables);
 foreach(['bh_password_resets','bh_email_verifications','bh_account_activation_tokens'] as $table){
  ec_create($db,$table,"CREATE TABLE `$table` (id INT AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED,used_at DATETIME NULL) ENGINE=InnoDB",$tables);
  $db->exec("INSERT INTO `$table`(user_id) VALUES (1),(2)");
 }
 $hash=password_hash('original password',PASSWORD_DEFAULT);
 $q=$db->prepare("INSERT INTO bh_users(email,password_hash,status,role) VALUES (?,?,'active',?)");
 foreach([['family@example.test','family'],['leader@example.test','leader'],['other@example.test','family'],['legacy@example.test','leader'],['social@example.test','family']] as [$email,$role])$q->execute([$email,$hash,$role]);
 $db->exec("INSERT INTO bh_organisers(user_id,email) VALUES (2,'public-contact@example.test'),(NULL,'legacy@example.test'),(NULL,'unlinked@example.test')");
 $db->exec("INSERT INTO bh_social_accounts(user_id,email) VALUES (5,'social@example.test')");
 $u=bh_customer_account($db,1);$s=['bh_user_id'=>1,'bh_customer_proof'=>bh_customer_account_proof($u)];
 ec_check(bh_ec_unique_email($db),'unique email index required');
 ec_check(bh_ec_issue($db,$s,'new@example.test','wrong')===null,'current password required');
 ec_check(bh_ec_issue($db,$s,'other@example.test','original password')===null,'occupied login refused');
 ec_check(bh_ec_issue($db,$s,'unlinked@example.test','original password')===null,'unlinked organiser address refused');
 $p=bh_ec_issue($db,$s,'new@example.test','original password');
 ec_check(is_array($p),'request issued for password account');
 $first=bh_ec_parse($p['old_token']);$second=bh_ec_parse($p['new_token']);
 ec_check($first!==null && $second!==null && $first['secret']!==$second['secret'],'independent confirmation tokens');
 ec_check(bh_ec_confirm($db,['request'=>$first['request'],'side'=>'new','secret'=>$first['secret']])==='invalid','old token cannot confirm new side');
 ec_check(bh_ec_confirm($db,$first)==='waiting','old confirmation alone insufficient');
 ec_check(bh_customer_account($db,1)['email']==='family@example.test','first proof leaves login unchanged');
 ec_check(bh_ec_confirm($db,$first)==='invalid','old token single use');
 ec_check(bh_ec_confirm($db,$second)==='complete','both confirmations change login');
 $current=bh_customer_account($db,1);
 ec_check($current['email']==='new@example.test' && !bh_customer_session_matches($s,$current),'confirmed login change revokes old sessions');
 ec_check(bh_ec_confirm($db,$second)==='invalid','completed proof cannot be reused');
 foreach(['bh_password_resets','bh_email_verifications','bh_account_activation_tokens'] as $table){
  ec_check((int)$db->query("SELECT COUNT(*) FROM `$table` WHERE user_id=1 AND used_at IS NULL")->fetchColumn()===0,$table.' old recovery links consumed');
  ec_check((int)$db->query("SELECT COUNT(*) FROM `$table` WHERE user_id=2 AND used_at IS NULL")->fetchColumn()===1,$table.' unrelated account untouched');
 }
 $s=['bh_user_id'=>1,'bh_customer_proof'=>bh_customer_account_proof($current)];
 $p=bh_ec_issue($db,$s,'second@example.test','original password');
 $db->exec("UPDATE bh_login_email_changes SET expires_at=NOW() WHERE user_id=1");
 ec_check(bh_ec_confirm($db,bh_ec_parse($p['old_token']))==='invalid','expired confirmation denied');
 $p=bh_ec_issue($db,$s,'second@example.test','original password');
 $db->prepare("UPDATE bh_users SET password_hash=? WHERE id=1")->execute([password_hash('new password',PASSWORD_DEFAULT)]);
 ec_check(bh_ec_confirm($db,bh_ec_parse($p['old_token']))==='invalid','password reset invalidates pending request');
 $leader=bh_customer_account($db,2);$ls=['bh_user_id'=>2,'bh_customer_proof'=>bh_customer_account_proof($leader)];
 $p=bh_ec_issue($db,$ls,'leader-new@example.test','original password');
 ec_check(bh_ec_confirm($db,bh_ec_parse($p['new_token']))==='waiting','new address may confirm first');
 ec_check(bh_ec_confirm($db,bh_ec_parse($p['old_token']))==='complete','explicitly linked leader may change login');
 ec_check($db->query("SELECT email FROM bh_organisers WHERE user_id=2")->fetchColumn()==='public-contact@example.test','public contact remains untouched');
 foreach([4,5] as $id){$u=bh_customer_account($db,$id);$s=['bh_user_id'=>$id,'bh_customer_proof'=>bh_customer_account_proof($u)];ec_check(bh_ec_issue($db,$s,'not-used@example.test','original password')===null,'legacy/social account requires review');}
}finally{foreach(array_reverse($tables) as $table)$db->exec("DROP TABLE `$table`");}
