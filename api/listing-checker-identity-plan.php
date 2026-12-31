<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/lib/listing-directory-schema.php';
require_once __DIR__.'/lib/staging-identity-repair-plan.php';
try {
    // Require independently approved staging connection identity. No default,
    // no --apply mode, and no data or schema writes.
    $expected=getenv('BH_APPROVED_STAGING_DATABASE');
    $fingerprint=getenv('BH_APPROVED_STAGING_FINGERPRINT');
    if($expected===false||!preg_match('/^SCSTAGING-[a-z0-9]+$/iD',$expected)||$fingerprint===false||!preg_match('/^[a-f0-9]{24}$/D',$fingerprint)) throw new RuntimeException('Explicit approved staging database and fingerprint are required.');
    // Refuse non-staging installations before loading any database config.
    if(basename(dirname(__DIR__))!=='staging_html') throw new RuntimeException('Staging document root required.');
    $_SERVER['DOCUMENT_ROOT']=dirname(__DIR__);
    require_once __DIR__.'/db.php';
    $db=bh_mysql();
    $connection=bh_listing_directory_connection($db);
    if(!hash_equals($expected,$connection['database'])||!hash_equals($fingerprint,$connection['connection_fingerprint'])) throw new RuntimeException('Connection does not match independently approved staging target.');
    $plan=bh_identity_repair_plan($db);
    echo json_encode(['read_only'=>true,'application_authorised'=>false,'plan'=>$plan,
        'warning'=>'Candidate SQL is for review only; backup, grant/dependency review, maintenance window, fresh validation and explicit staging approval required.'],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
    exit(count(array_filter($plan,static fn($p)=>$p['status']==='blocked'))?2:0);
} catch(Throwable $e) {
    fwrite(STDERR,"Identity plan unavailable: verify approved staging configuration and metadata access. No changes made.\n");exit(2);
}
