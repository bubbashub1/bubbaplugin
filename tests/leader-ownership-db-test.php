<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/../api/leader-ownership.php';

function bh_check(bool $result,string $label): void {
    if (!$result) throw new RuntimeException($label);
    echo 'PASS: '.$label.PHP_EOL;
}
$base=['HTTP_HOST'=>'stage.example.test','HTTP_ORIGIN'=>'https://stage.example.test','HTTP_SEC_FETCH_SITE'=>'same-origin'];
bh_check(bh_leader_same_origin($base),'same-origin HTTPS POST');
foreach ([
    ['HTTP_ORIGIN'=>'https://another.example.test'],
    ['HTTP_ORIGIN'=>'http://stage.example.test'],
    ['HTTP_ORIGIN'=>'https://stage.example.test:8443'],
    ['HTTP_ORIGIN'=>'null'],
    ['HTTP_SEC_FETCH_SITE'=>'same-site'],
    ['HTTP_SEC_FETCH_SITE'=>'cross-site'],
    ['HTTP_ORIGIN'=>''],
    ['HTTP_ORIGIN'=>'https://user@stage.example.test'],
] as $i=>$change) bh_check(!bh_leader_same_origin(array_replace($base,$change)),'reject unsafe origin '.$i);
bh_check(bh_leader_same_origin(['HTTP_HOST'=>'stage.example.test','HTTP_REFERER'=>'https://stage.example.test/leader/classes.html']),'same-origin Referer fallback');

$dbName=getenv('DB_NAME');
if ($dbName !== 'bubbahub_test') throw new RuntimeException('Synthetic test database required');
$db=new PDO('mysql:host='.(getenv('DB_HOST') ?: '127.0.0.1').';port='.(getenv('DB_PORT') ?: '3306').';dbname='.$dbName.';charset=utf8mb4',
    getenv('DB_USER') ?: 'root',getenv('DB_PASSWORD') ?: '',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec("CREATE TEMPORARY TABLE bh_organisers(id BIGINT PRIMARY KEY,user_id BIGINT NULL,status VARCHAR(20),plan VARCHAR(20),email VARCHAR(190)) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE bh_activities(id BIGINT PRIMARY KEY,organiser_id BIGINT NOT NULL,status VARCHAR(20)) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE bh_leader_faqs(id BIGINT AUTO_INCREMENT PRIMARY KEY,organiser_id BIGINT NOT NULL,activity_id BIGINT NULL,question VARCHAR(500),answer TEXT,status VARCHAR(20),sort_order INT) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE bh_user_subscriptions(user_id BIGINT,plan VARCHAR(20),status VARCHAR(20),expires_at DATETIME NULL) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE bh_admin_leader_promotions(leader_user_id BIGINT,active TINYINT) ENGINE=InnoDB");
$db->exec("INSERT INTO bh_organisers VALUES (1,101,'published','free','one@example.test'),(2,102,'published','pro','two@example.test'),(3,103,'suspended','free','three@example.test'),(4,NULL,'published','free','unlinked@example.test')");
$db->exec("INSERT INTO bh_activities VALUES (11,1,'published'),(12,1,'archived'),(21,2,'draft')");
bh_check((int)bh_leader_linked_organiser($db,101)['id']===1,'explicit organiser link');
bh_check(bh_leader_linked_organiser($db,103)===null,'suspended organiser denied');
bh_check(bh_leader_linked_organiser($db,104)===null,'unlinked user denied');
$db->exec("INSERT INTO bh_organisers VALUES (5,101,'published','free','duplicate@example.test')");
bh_check(bh_leader_linked_organiser($db,101)===null,'ambiguous link denied');
$db->exec("DELETE FROM bh_organisers WHERE id=5");
bh_check(bh_leader_activity_owned($db,1,11),'owner listing permitted');
bh_check(!bh_leader_activity_owned($db,1,21),'other organiser listing denied');
bh_check(!bh_leader_activity_owned($db,1,12),'archived listing denied');
bh_check(!bh_leader_is_pro($db,bh_leader_linked_organiser($db,101),101),'free organiser');
bh_check(bh_leader_is_pro($db,bh_leader_linked_organiser($db,102),102),'Pro organiser');
$write=static fn(int $user,int $org,int $id,?int $activity,bool $pro=false)=>bh_leader_write_faq($db,$user,$org,$pro,$id,$activity,'Synthetic question','Synthetic answer','draft',0);
bh_check($write(101,1,0,21)['error']==='activity_not_found','foreign FAQ association denied on create');
bh_check((int)$db->query('SELECT COUNT(*) FROM bh_leader_faqs')->fetchColumn()===0,'foreign write changed no records');
$created=$write(101,1,0,11);
bh_check($created['status']===200,'own FAQ created');
$id=$created['id'];
bh_check($write(101,1,$id,21)['error']==='activity_not_found','foreign reassociation denied');
bh_check($write(102,2,$id,21,true)['error']==='faq_not_found','cross-organiser FAQ edit denied');
bh_check($write(102,1,$id,11)['error']==='organiser_required','mismatched session and organiser denied');
bh_check((int)$db->query('SELECT activity_id FROM bh_leader_faqs WHERE id='.(int)$id)->fetchColumn()===11,'denied operations preserved link');
bh_check($write(101,1,$id,11)['status']===200,'unchanged own FAQ save permitted');
for ($i=0;$i<4;$i++) bh_check($write(101,1,0,null)['status']===200,'free organisation-level FAQ '.($i+2));
bh_check($write(101,1,0,null)['error']==='faq_limit_reached','shared Free FAQ creation quota enforced');
bh_check($write(102,2,0,21,true)['status']===200,'Pro own draft listing FAQ permitted');
