<?php
declare(strict_types=1);

/**
 * Some PHP session save handlers emit a warning when writing fails even
 * if session_write_close() returns true. Do not acknowledge login on that path.
 */
function bh_session_persist(): bool {
    if (session_status() !== PHP_SESSION_ACTIVE) return false;
    $failed = false;
    set_error_handler(static function (int $severity) use (&$failed): bool {
        $failed = true;
        return true;
    }, E_WARNING | E_NOTICE);
    try {
        return session_write_close() && !$failed;
    } catch (Throwable $e) {
        return false;
    } finally {
        restore_error_handler();
    }
}
