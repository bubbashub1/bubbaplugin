<?php
declare(strict_types=1);
// CLI-only synthetic tests. No database or actual family records needed.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = sys_get_temp_dir() . '/bh-avatar-test-' . bin2hex(random_bytes(8));
$dir = $root . '/uploads/children';
function check(bool $result, string $label): void {
    if (!$result) throw new RuntimeException($label);
    echo "PASS: " . $label . PHP_EOL;
}
function removeFixture(string $path): void {
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) as $entry) {
        if ($entry !== '.' && $entry !== '..') removeFixture($path . '/' . $entry);
    }
    rmdir($path);
}
try {
    mkdir($root . '/api', 0700, true);
    mkdir($dir, 0700, true);
    copy(__DIR__ . '/../api/child-avatar-storage.php', $root . '/api/child-avatar-storage.php');
    require $root . '/api/child-avatar-storage.php';
    $path = 'uploads/children/child-41-0123456789abcdef.jpg';
    $file = $root . '/' . $path;
    file_put_contents($file, 'synthetic file');
    check(bh_hub_child_avatar_file(41, $path) === realpath($file), 'valid issued filename resolves');
    check(bh_hub_child_avatar_file(42, $path) === null, 'different child id denied');
    check(bh_hub_child_avatar_file(41, 'uploads/children/../child-41-0123456789abcdef.jpg') === null, 'traversal denied');
    check(bh_hub_child_avatar_file(41, 'https://example.invalid/photo.jpg') === null, 'external URL denied');
    check(bh_hub_child_avatar_file(41, 'uploads/children/child-41-0123456789abcdef.php') === null, 'unsupported extension denied');
    check(bh_hub_child_avatar_file(41, null) === null, 'missing photo denied');
    $rows = bh_hub_child_avatar_urls([['id'=>41,'photo_path'=>$path], ['id'=>42,'photo_path'=>$path]]);
    check($rows[0]['photo_path'] === '/api/my-hub.php?view=child_avatar&id=41', 'owner API URL replaces static path');
    check($rows[1]['photo_path'] === null, 'mismatched path is not disclosed');
    $link = $dir . '/child-41-ffffffffffffffff.jpg';
    if (function_exists('symlink') && @symlink($file, $link)) {
        check(bh_hub_child_avatar_file(41, 'uploads/children/' . basename($link)) === null, 'symlink denied');
    }
    check(bh_hub_child_avatar_cleanup(41, $path) && !file_exists($file), 'owned file removed');
    check(bh_hub_child_avatar_file(41, $path) === null, 'deleted file no longer resolves');
} finally {
    removeFixture($root);
}
