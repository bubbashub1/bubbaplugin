<?php
declare(strict_types=1);
// Retired legacy social endpoint: all sign-ins use the current native auth
// endpoint's provider checks, nonce/CSRF and customer session binding.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
http_response_code(410);
echo json_encode(['ok'=>false,'error'=>'legacy_sign_in_retired','message'=>'Please use the current Bubba Hub sign-in page.','redirect'=>'/auth.html?context=leader']);
