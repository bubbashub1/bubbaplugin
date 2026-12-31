<?php
declare(strict_types=1);

// Resolve only filenames issued by this API, never a client-supplied filesystem path.
function bh_hub_child_avatar_dir(): ?string {
    $root = realpath(dirname(__DIR__));
    if ($root === false) return null;
    $dir = $root . '/uploads/children';
    return realpath($dir) === $dir && is_dir($dir) ? $dir : null;
}

function bh_hub_child_avatar_file(int $childId, ?string $storedPath): ?string {
    if ($childId < 1 || !is_string($storedPath) ||
        !preg_match('~\Auploads/children/child-' . $childId . '-[a-f0-9]{16}\.(jpg|png|webp)\z~', $storedPath)) {
        return null;
    }
    $dir = bh_hub_child_avatar_dir();
    if ($dir === null) return null;
    $file = $dir . '/' . basename($storedPath);
    return !is_link($file) && realpath($file) === $file && is_file($file) ? $file : null;
}

function bh_hub_child_avatar_urls(array $children): array {
    foreach ($children as &$child) {
        $id = (int)$child['id'];
        $child['photo_path'] = bh_hub_child_avatar_file($id, $child['photo_path'] ?? null) !== null
            ? '/api/my-hub.php?view=child_avatar&id=' . $id
            : null;
    }
    unset($child);
    return $children;
}

// The caller must already have locked/updated an owned child record.
function bh_hub_child_avatar_cleanup(int $childId, string $storedPath): bool {
    if ($storedPath === '') return true;
    $file = bh_hub_child_avatar_file($childId, $storedPath);
    if ($file === null || !@unlink($file)) {
        // Never log a child's identifier, path or other personal data.
        error_log('Bubba Hub child avatar cleanup requires review');
        return false;
    }
    return true;
}
