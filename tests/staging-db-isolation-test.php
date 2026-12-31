<?php
declare(strict_types=1);
// Synthetic fixture: never call MySQL and never read actual hosting configuration.
$root=sys_get_temp_dir().'/bh-db-isolation-'.bin2hex(random_bytes(8));
mkdir($root);mkdir($root.'/staging_html');mkdir($root.'/staging_html/api');mkdir($root.'/public_html');
copy(__DIR__.'/../api/db.php',$root.'/staging_html/api/db.php');
require $root.'/staging_html/api/db.php';
$trap="<?php throw new LogicException('Unsafe database fallback accessed');";
file_put_contents($root.'/github-deploy-config.php',$trap);
file_put_contents($root.'/database-config-public_html.php',$trap);
file_put_contents($root.'/staging_html/api/config.php',$trap);
file_put_contents($root.'/wp-config.php',"<?php define('DB_HOST','invalid.example'); define('DB_NAME','unused'); define('DB_USER','unused'); define('DB_PASSWORD','unused');");
function expect_staging_rejection(string $expected): void {
    try{bh_mysql();}catch(RuntimeException $e){
        if(!($e instanceof PDOException)&&str_contains($e->getMessage(),$expected))return;
        throw $e;
    }
    throw new LogicException('Staging accepted an unsafe configuration');
}
try{
    $_SERVER['DOCUMENT_ROOT']=$root.'/staging_html';unset($_SERVER['HTTP_HOST']);
    expect_staging_rejection('Staging requires a private');
    $_SERVER['DOCUMENT_ROOT']=''; // CLI uses the deployed code location.
    expect_staging_rejection('Staging requires a private');
    $_SERVER['DOCUMENT_ROOT']=$root.'/public_html';$_SERVER['HTTP_HOST']='Staging.BubbaHub.co.uk.:443';
    expect_staging_rejection('Staging requires a private');
    file_put_contents($root.'/database-config-staging_html.php','<?php return ["db"=>["host"=>"unused"]];');
    expect_staging_rejection('No complete server database configuration');
}finally{
    foreach(['github-deploy-config.php','database-config-public_html.php','database-config-staging_html.php','wp-config.php','staging_html/api/config.php','staging_html/api/db.php'] as $path)if(is_file($root.'/'.$path))unlink($root.'/'.$path);
    rmdir($root.'/staging_html/api');rmdir($root.'/staging_html');rmdir($root.'/public_html');rmdir($root);
}
echo "Staging database isolation regression passed\n";
