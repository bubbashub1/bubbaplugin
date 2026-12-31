<?php
declare(strict_types=1);
require_once __DIR__.'/../api/lib/listing-checker-cycle.php';
if(getenv('LISTING_CHECKER_TEST_MYSQL')!=='1'){echo "Disposable MySQL fixture required; skipped\n";exit;}
function confirm_one(bool $condition,string $message): void {if(!$condition)throw new RuntimeException($message);}
// Dedicated disposable service; never consult server or production configuration.
$db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_checker_manual_test','root','root',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE bh_activities (id BIGINT UNSIGNED PRIMARY KEY, title VARCHAR(190), price_from DECIMAL(10,2), is_free TINYINT) ENGINE=InnoDB");
$db->exec("INSERT INTO bh_activities VALUES (41,'A group',NULL,0),(42,'B group',0,1),(43,'C group',NULL,0)");
$db->exec("INSERT INTO bh_listing_check_queue(check_type,target_id,target_term_id,status,next_check_at) VALUES ('health',41,0,'pending',NOW()),('health',42,0,'pending',DATE_ADD(NOW(), INTERVAL 1 DAY))");
bh_listing_save_setting($db,'health_enabled','0');
bh_listing_save_setting($db,'window_start','00:00');bh_listing_save_setting($db,'window_end','23:59');
bh_listing_save_setting($db,'health_run_now','1');bh_listing_save_setting($db,'health_last_scheduled_day','2026-01-01');
bh_listing_checkpoint($db,'health','A group',41);
confirm_one(bh_listing_request_health_one($db,42),'Queue first target');
confirm_one(bh_listing_request_health_one($db,42),'Repeated request for same target is idempotent');
confirm_one(!bh_listing_request_health_one($db,41),'Different target cannot overwrite queued request');
$before=$db->query('SELECT * FROM bh_activities ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$tmp=sys_get_temp_dir().'/bh-health-one-'.bin2hex(random_bytes(8));
mkdir($tmp);mkdir($tmp.'/lib');
foreach(['listing-checker-health-cron.php','lib/listing-checker-cycle.php','lib/listing-directory-schema.php'] as $file)copy(__DIR__.'/../api/'.$file,$tmp.'/'.$file);
// The copied worker is unchanged; only its connector is replaced by a test fixture.
file_put_contents($tmp.'/db.php', <<<'STUB'
<?php
function bh_mysql(): PDO {return new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_checker_manual_test','root','root',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
STUB);
$run=static function() use($tmp): string {
    $lines=[];$status=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($tmp.'/listing-checker-health-cron.php').' 2>&1',$lines,$status);
    if($status!==0)throw new RuntimeException('Worker failed in fixture: '.implode("\n",$lines));
    return implode("\n",$lines);
};
try{
    confirm_one(str_contains($run(),'disabled'),'Disabled health worker must not process the manual request');
    confirm_one(bh_listing_manual_health_target(bh_listing_worker_settings($db))===42,'Disabled request remains queued');
    bh_listing_save_setting($db,'health_enabled','1');bh_listing_save_setting($db,'health_paused','1');
    confirm_one(str_contains($run(),'paused'),'Paused health worker must not process the manual request');
    bh_listing_save_setting($db,'health_paused','0');
    $db->exec('ALTER TABLE bh_activities DROP PRIMARY KEY');
    confirm_one(str_contains($run(),'record IDs are not verified'),'Unsafe unindexed directory cannot process a queued check');
    confirm_one(bh_listing_manual_health_target(bh_listing_worker_settings($db))===42,'Identity gate preserves individual request');
    confirm_one((int)$db->query('SELECT COUNT(*) FROM bh_listing_check_runs')->fetchColumn()===0,'Identity gate creates no run');
    confirm_one(bh_listing_cursor(bh_listing_worker_settings($db),'health')===['A group',41],'Identity gate preserves cursor');
    $db->exec('ALTER TABLE bh_activities ADD PRIMARY KEY(id)');
    $db->exec("INSERT INTO bh_activities VALUES (0,'Invalid fixture ID',NULL,0)");
    confirm_one(str_contains($run(),'record IDs are not verified'),'A unique zero activity ID still blocks worker processing');
    confirm_one(bh_listing_manual_health_target(bh_listing_worker_settings($db))===42,'Invalid ID gate preserves manual request');
    $db->exec('DELETE FROM bh_activities WHERE id=0');
    $db->exec('CREATE TABLE bh_sessions(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
    $db->exec('INSERT INTO bh_sessions VALUES (0)');
    confirm_one(str_contains($run(),'record IDs are not verified'),'A zero legacy session ID blocks worker processing');
    confirm_one((int)$db->query('SELECT COUNT(*) FROM bh_listing_check_runs')->fetchColumn()===0,'Invalid IDs create no run history');
    $db->exec('DROP TABLE bh_sessions');
    $result=json_decode($run(),true,512,JSON_THROW_ON_ERROR);
    confirm_one($result['processed']===1&&$result['manual_target_id']===42,'Only requested individual processed');
    confirm_one($result['remaining_first_check']===2,'Coverage includes unqueued existing listings');
    $checked=$db->query("SELECT target_id FROM bh_listing_check_queue WHERE last_checked_at IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    confirm_one(array_map('intval',$checked)===[42],'No other target checked');
    $saved=bh_listing_worker_settings($db);
    confirm_one(bh_listing_manual_health_target($saved)===0,'Terminal request cleared');
    confirm_one($saved['health_run_now']==='1'&&$saved['health_last_scheduled_day']==='2026-01-01','Daily batch request and day untouched');
    confirm_one(bh_listing_cursor($saved,'health')===['A group',41],'Daily cursor untouched');
    bh_listing_save_setting($db,'health_manual_target_id','malformed');
    confirm_one(str_contains($run(),'cleared without processing a batch'),'Malformed request must not fall through to a batch');
    confirm_one((int)$db->query('SELECT COUNT(*) FROM bh_listing_check_runs')->fetchColumn()===1,'Malformed request created no run');
    confirm_one($db->query('SELECT * FROM bh_activities ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$before,'Directory rows unchanged');
}finally{
    foreach(['listing-checker-health-cron.php','lib/listing-checker-cycle.php','lib/listing-directory-schema.php','db.php'] as $file)unlink($tmp.'/'.$file);
    rmdir($tmp.'/lib');rmdir($tmp);
}
echo "Individual listing health worker fixture passed\n";
