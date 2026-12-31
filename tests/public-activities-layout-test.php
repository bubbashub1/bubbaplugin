<?php
declare(strict_types=1);
if(getenv('LISTING_CHECKER_TEST_MYSQL')!=='1'){echo "Disposable MySQL fixture required; skipped\n";exit;}
function public_check(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);}
$db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_checker_public_test','root','root',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE bh_organisers(id BIGINT PRIMARY KEY,organisation_name VARCHAR(190),email VARCHAR(190),phone VARCHAR(80),website VARCHAR(255)) ENGINE=InnoDB');
$db->exec('CREATE TABLE bh_activities(id BIGINT PRIMARY KEY,organiser_id BIGINT,title VARCHAR(190),slug VARCHAR(190),description TEXT,updated_at DATETIME,category VARCHAR(120),age_range VARCHAR(255),price_from DECIMAL(10,2),booking_url VARCHAR(500),image_path VARCHAR(500),status VARCHAR(20)) ENGINE=InnoDB');
$db->exec("INSERT INTO bh_organisers VALUES(1,'Example organiser',NULL,NULL,NULL)");
$db->exec("INSERT INTO bh_activities VALUES (1,1,'A group','a-group','A',NOW(),'Music','0-5',0,NULL,NULL,'published'),(2,1,'B group','b-group','B',NOW(),'Music','0-5',5,NULL,NULL,'published'),(3,1,'Private draft','private-draft','C',NOW(),'Music','0-5',5,NULL,NULL,'draft')");
$db->exec('CREATE TABLE bh_venues(id BIGINT PRIMARY KEY,activity_id BIGINT,venue_name VARCHAR(190),address TEXT,town VARCHAR(120),region VARCHAR(120)) ENGINE=InnoDB');
$db->exec("INSERT INTO bh_venues VALUES(10,1,'A Hall','High Street','Exeter','Devon'),(11,2,'B Hall','Low Street','Plymouth','Devon')");
$db->exec('CREATE TABLE bh_sessions(id BIGINT PRIMARY KEY,venue_id BIGINT,day_of_week INT,start_time TIME,end_time TIME,price DECIMAL(10,2)) ENGINE=InnoDB');
$db->exec("INSERT INTO bh_sessions VALUES(21,10,2,'10:00:00','11:00:00',0),(22,11,5,'11:00:00','12:00:00',5)");
$tmp=sys_get_temp_dir().'/bh-public-layout-'.bin2hex(random_bytes(8));mkdir($tmp);mkdir($tmp.'/lib');
copy(__DIR__.'/../api/activities.php',$tmp.'/activities.php');copy(__DIR__.'/../api/lib/public-activity-layout.php',$tmp.'/lib/public-activity-layout.php');
file_put_contents($tmp.'/db.php', <<<'STUB'
<?php
function bh_mysql(): PDO {return new PDO('mysql:host=127.0.0.1;port=3306;dbname=listing_checker_public_test','root','root',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);}
STUB);
file_put_contents($tmp.'/run.php','<?php $_GET=json_decode($argv[1],true,512,JSON_THROW_ON_ERROR); require __DIR__."/activities.php";');
$get=static function(array $params=[])use($tmp):array{
    $output=[];$exit=0;exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($tmp.'/run.php').' '.escapeshellarg(json_encode($params)).' 2>&1',$output,$exit);
    if($exit!==0)throw new RuntimeException('API fixture failed: '.implode("\n",$output));
    $data=json_decode(implode("\n",$output),true,512,JSON_THROW_ON_ERROR);if(!($data['ok']??false))throw new RuntimeException('API fixture error: '.json_encode($data));
    return array_column($data['data'],null,'id');
};
try{
    $legacy=$get(['per_page'=>100]);public_check(count($legacy)===2&&!isset($legacy[3]),'Legacy-only public listing load excludes private drafts');
    public_check($legacy[1]['venues'][0]['id']===10&&count($legacy[1]['sessions'])===1&&$legacy[1]['sessions'][0]['id']===21,'Legacy-only direct venue session is returned without modern schedule table');
    public_check($legacy[1]['sessions'][0]['class_name']===''&&$legacy[1]['sessions'][0]['duration_minutes']===60,'Optional legacy class name and duration handled');
    public_check(array_keys($get(['day'=>2]))===[1],'Legacy day filter uses directly owned session');
    $db->exec('CREATE TABLE bh_activity_schedules(id BIGINT PRIMARY KEY,activity_id BIGINT,venue_id BIGINT) ENGINE=InnoDB');
    $db->exec('INSERT INTO bh_activity_schedules VALUES(30,1,10)');
    $partial=$get();public_check(array_column($partial[1]['sessions'],'id')===[21]&&array_keys($get(['day'=>2]))===[1],'Partially installed schedule layout cannot suppress working legacy timetable');
    $db->exec('DROP TABLE bh_activity_schedules');
    $db->exec('CREATE TABLE bh_activity_schedules(id BIGINT PRIMARY KEY,activity_id BIGINT,venue_id BIGINT,day_of_week INT,start_time TIME,end_time TIME) ENGINE=InnoDB');
    $db->exec("INSERT INTO bh_activity_schedules VALUES(31,1,10,3,'09:00:00','10:00:00'),(32,2,10,4,'14:00:00','15:00:00')");
    $db->exec('CREATE TABLE bh_activity_venues(activity_id BIGINT,venue_id BIGINT,PRIMARY KEY(activity_id,venue_id)) ENGINE=InnoDB');
    $db->exec('INSERT INTO bh_activity_venues VALUES(2,10)');
    $mixed=$get();public_check(array_column($mixed[1]['sessions'],'id')===[31],'Modern schedule takes precedence over legacy session for same activity and venue');
    public_check(array_column($mixed[2]['sessions'],'id')===[32,22],'Shared venue receives only the second activity own modern session plus its own legacy venue');
    $venueIds=array_column($mixed[2]['venues'],'id');sort($venueIds);public_check($venueIds===[10,11],'Both direct and linked/scheduled venues visible once');
    public_check($get(['day'=>2])===[]&&array_keys($get(['day'=>4]))===[2],'Day filter matches the same precedence rules as displayed sessions');
    $db->exec('ALTER TABLE bh_venues DROP COLUMN activity_id, RENAME COLUMN venue_name TO name, RENAME COLUMN address TO address_line_1');
    $db->exec('DROP TABLE bh_activity_venues');
    $modern=$get();public_check($modern[1]['venues'][0]['name']==='A Hall'&&$modern[1]['venues'][0]['address']==='High Street','Modern schedule-only layout joins normalized venue columns without direct activity_id');
    public_check(array_column($modern[1]['sessions'],'id')===[31]&&array_column($modern[2]['sessions'],'id')===[32],'Shared venue legacy rows never leak into modern activities');
    public_check(array_keys($get(['day'=>3]))===[1],'Modern day filter works without junction or direct venue');
    $db->exec("INSERT INTO bh_activity_schedules VALUES(33,1,NULL,5,'14:00:00','15:00:00'),(34,1,999,6,'14:00:00','15:00:00')");
    $unassigned=$get();$sessions=array_column($unassigned[1]['sessions'],null,'id');
    public_check(isset($sessions[33])&&$sessions[33]['venue_id']===null&&!isset($sessions[34]),'Activity-owned unassigned schedule is visible; orphan is not');
    public_check(array_keys($get(['day'=>5]))===[1]&&$get(['day'=>6])===[],'Unassigned venue schedule supports day filter without treating orphan as valid');
    $db->exec('DROP TABLE bh_activity_schedules');
    $none=$get();public_check(count($none)===2&&$none[1]['venues']===[]&&$none[1]['sessions']===[],'Unsupported/absent relationship remains empty instead of causing HTTP 500');
    public_check($get(['day'=>3])===[],'Without any supported sessions a day filter cannot match');
}finally{foreach(['activities.php','lib/public-activity-layout.php','db.php','run.php'] as $file)unlink($tmp.'/'.$file);rmdir($tmp.'/lib');rmdir($tmp);}
echo "Public activities API relationship compatibility fixture passed\n";
