<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/staging-identity-repair-plan.php';
function check(bool $ok,string $message):void {if(!$ok)throw new RuntimeException($message);}
$column=['COLUMN_TYPE'=>'bigint(20) unsigned','IS_NULLABLE'=>'NO','COLUMN_DEFAULT'=>null,'EXTRA'=>'','COLUMN_COMMENT'=>''];
$meta=['TABLE_TYPE'=>'BASE TABLE','ENGINE'=>'InnoDB','columns'=>['id'=>$column],'primary'=>[],'dependencies'=>0,'triggers'=>0,'auto_increment_columns'=>0];
$clean=['rows'=>1308,'invalid'=>0,'duplicate_or_null'=>0];
check(bh_identity_repair_decision('bh_activities',$meta,$clean)['status']==='review_candidate','Clean legacy ID offers review-only proposal');
foreach(['bh_organisers','bh_sessions','bh_users'] as $t)check(bh_identity_repair_decision($t,$meta,$clean)['proposed_sql']===null,'Manual identity tables must never offer DDL');
foreach([['invalid'=>1],['duplicate_or_null'=>3]] as $bad)check(bh_identity_repair_decision('bh_activities',$meta,array_replace($clean,$bad))['proposed_sql']===null,'Invalid or duplicate IDs must block DDL');
foreach([['TABLE_TYPE'=>'VIEW'],['ENGINE'=>'MyISAM'],['primary'=>['other']],['dependencies'=>1],['triggers'=>1],['auto_increment_columns'=>1]] as $bad)check(bh_identity_repair_decision('bh_venues',array_replace($meta,$bad),$clean)['proposed_sql']===null,'Unexpected metadata blocks proposal');
$wrong=$meta;$wrong['columns']['id']['COLUMN_TYPE']='int unsigned';check(bh_identity_repair_decision('bh_activities',$wrong,$clean)['proposed_sql']===null,'Never widen unknown id type implicitly');
$wrong=$meta;$wrong['columns']['id']['COLUMN_COMMENT']='legacy reference';check(bh_identity_repair_decision('bh_activities',$wrong,$clean)['proposed_sql']===null,'Preserve column comments');
check(bh_identity_repair_decision('bh_activities',$meta,[])['status']==='blocked','Missing aggregate counts fail closed');
$p=$meta;$p['primary']=['id'];$p['columns']['id']['EXTRA']='auto_increment';$p['auto_increment_columns']=1;
check(bh_identity_repair_decision('bh_venues',$p,$clean)['status']==='already_keyed','Already repaired identity is a no-op');
if(getenv('LISTING_CHECKER_TEST_MYSQL')==='1'){
    $db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_identity_plan_test;charset=utf8mb4','root',(string)getenv('MYSQL_PWD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    foreach(bh_identity_repair_targets() as $table=>$keys) {
        $defs=implode(',',array_map(static fn($k)=>'`'.$k.'` BIGINT UNSIGNED NOT NULL',$keys));
        $db->exec('CREATE TABLE `'.$table.'` ('.$defs.') ENGINE=InnoDB');
        $db->exec('INSERT INTO `'.$table.'` VALUES '.(count($keys)===1?'(5),(9)':'(5,9),(9,5)'));
    }
    $db->exec('INSERT INTO bh_organisers VALUES (0)');
    $db->exec('INSERT INTO bh_sessions VALUES (0)');
    $db->exec('INSERT INTO bh_users VALUES (0),(0),(0),(0)');
    $plan=array_column(bh_identity_repair_plan($db),null,'table');
    foreach(['bh_activities','bh_venues','bh_activity_schedules','bh_activity_venues'] as $t)check($plan[$t]['status']==='review_candidate','Clean fixture offers candidate');
    foreach(['bh_organisers','bh_sessions','bh_users'] as $t)check($plan[$t]['status']==='blocked'&&$plan[$t]['proposed_sql']===null,'Dirty fixture blocks repair');
    check($plan['bh_users']['counts']['invalid']===4&&$plan['bh_users']['counts']['duplicate_or_null']===3,'Four zero users yield three excess IDs');
    // Deliberate DDL test ONLY in the throwaway loopback database; never in application CLI.
    foreach(['bh_activities','bh_venues','bh_activity_schedules','bh_activity_venues'] as $t)$db->exec($plan[$t]['proposed_sql']);
    foreach(['bh_activities','bh_venues','bh_activity_schedules'] as $t){
        check($db->query('SELECT GROUP_CONCAT(id ORDER BY id) FROM `'.$t.'`')->fetchColumn()==='5,9','Existing IDs preserved');
        $db->exec('INSERT INTO `'.$t.'` () VALUES ()');check((int)$db->lastInsertId()>9,'New IDs generated above existing maximum');
    }
    $again=array_column(bh_identity_repair_plan($db),null,'table');
    check($again['bh_activities']['status']==='already_keyed'&&$again['bh_activity_venues']['status']==='already_keyed','Repeated plan does not propose changes');
    check($again['bh_users']['counts']===$plan['bh_users']['counts'],'User rows unchanged');
}
echo "Staging identity repair plan tests passed\n";
