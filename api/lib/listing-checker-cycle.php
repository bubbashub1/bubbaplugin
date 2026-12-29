<?php
declare(strict_types=1);

/** Settings are claimed under the worker's existing advisory lock. No new tables. */
function bh_listing_worker_settings(PDO $db): array {
    return $db->query('SELECT setting_key,setting_value FROM bh_listing_checker_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function bh_listing_daily_due(DateTimeImmutable $now, string $lastDay, string $preferred, bool $manual): bool {
    // Fail closed on malformed persisted schedule settings, even for manual runs.
    if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $preferred)) return false;
    return $manual || ($lastDay !== $now->format('Y-m-d') && $now->format('H:i') >= $preferred);
}

function bh_listing_save_setting(PDO $db, string $key, string $value): void {
    $q = $db->prepare('INSERT INTO bh_listing_checker_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    if (!$q->execute([$key, $value])) throw new RuntimeException('Unable to save listing setting');
}

/** Call only while holding the worker lock. Manual requests still respect disabled/pause/window/day. */
function bh_listing_claim_day(PDO $db, string $worker, DateTimeImmutable $now): bool {
    $settings = bh_listing_worker_settings($db);
    if (($settings[$worker.'_enabled'] ?? '0') !== '1' || ($settings[$worker.'_paused'] ?? '0') === '1') return false;
    // Recheck the current window and active days under the worker lock.
    $days = json_decode($settings['active_days'] ?? '[1,2,3,4,5,6,7]', true);
    if (!is_array($days) || !in_array((int)$now->format('N'), array_map('intval', $days), true)) return false;
    $start = $settings['window_start'] ?? '00:00';
    $end = $settings['window_end'] ?? '23:59';
    foreach ([$start, $end] as $time) {
        if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) return false;
    }
    $clock = $now->format('H:i');
    if (($start <= $end && ($clock < $start || $clock > $end)) ||
        ($start > $end && $clock > $end && $clock < $start)) return false;
    $manual = ($settings[$worker.'_run_now'] ?? '0') === '1';
    if (!bh_listing_daily_due($now, $settings[$worker.'_last_scheduled_day'] ?? '', $settings['preferred_start_time'] ?? '02:00', $manual)) return false;
    // Consume the manual request and record the daily claim atomically.
    // Workers call this before starting their own processing transactions.
    if ($db->inTransaction()) throw new LogicException('Listing claim requires its own transaction');
    if (!$db->beginTransaction()) throw new RuntimeException('Unable to begin listing claim');
    try {
        if ($manual) {
            $q = $db->prepare("UPDATE bh_listing_checker_settings SET setting_value='0' WHERE setting_key=? AND setting_value='1'");
            if (!$q->execute([$worker.'_run_now'])) throw new RuntimeException('Unable to consume listing request');
            if ($q->rowCount() !== 1) {
                $db->rollBack();
                return false;
            }
        }
        // Scheduled attempts are once per local calendar day, even if later work fails.
        bh_listing_save_setting($db, $worker.'_last_scheduled_day', $now->format('Y-m-d'));
        if (!$db->commit()) throw new RuntimeException('Unable to commit listing claim');
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function bh_listing_cursor(array $settings, string $worker): array {
    $cursor = json_decode((string)($settings[$worker.'_cursor'] ?? ''), true);
    return is_array($cursor) ? [(string)($cursor['title'] ?? ''), (int)($cursor['id'] ?? 0)] : ['', 0];
}

function bh_listing_checkpoint(PDO $db, string $worker, string $title, int $id): void {
    bh_listing_save_setting($db, $worker.'_cursor', json_encode(['title'=>$title,'id'=>$id], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
}

/** Only the proposed fields block further research, not the entire listing. */
function bh_listing_research_blocked_fields(array $findings): array {
    $blocked = [];
    foreach ($findings as $finding) {
        $candidate = json_decode((string)($finding['candidate_json'] ?? ''), true);
        if (!is_array($candidate)) continue;
        if ($finding['finding_type'] === 'auto_research_suggestions' && in_array($finding['review_status'], ['new','follow_up'], true)) {
            $fields = array_keys((array)($candidate['suggested_fields'] ?? []));
        } elseif ($finding['finding_type'] === 'auto_research_no_suggestions') {
            // SQL has already restricted this to recent completed attempts.
            $fields = (array)($candidate['missing_fields'] ?? []);
        } else continue;
        foreach ($fields as $field) if (is_string($field)) $blocked[$field] = true;
    }
    return array_keys($blocked);
}

/** NULL/blank means unknown; zero is a valid advertised price. */
function bh_listing_price_known($value): bool {
    return $value !== null && $value !== '' && is_numeric($value) && (float)$value >= 0;
}

/** Prefer a populated activity field, but retain an existing linked value when blank. */
function bh_listing_first_nonblank(array $row, array $keys): string {
    foreach ($keys as $key) {
        $value = trim((string)($row[$key] ?? ''));
        if ($value !== '') return $value;
    }
    return '';
}

/** Format warning only: do not assert that a telephone number is in service. */
function bh_listing_telephone_valid(string $value): bool {
    if (!preg_match('/^\+?[0-9() .-]{7,25}$/D', $value)) return false;
    $digits = preg_replace('/[^0-9]/', '', $value);
    return strlen($digits) >= 7 && strlen($digits) <= 15;
}

/** NULL is not assessable with the installed schema. True means a missing field. */
function bh_listing_price_missing(array $row): ?bool {
    if ((int)($row['is_free'] ?? 0) === 1) return false;
    if (!array_key_exists('price_from',$row) && !array_key_exists('priced_session_count',$row)) return null;
    return !bh_listing_price_known($row['price_from'] ?? null) && (int)($row['priced_session_count'] ?? 0) === 0;
}

function bh_listing_timetable_missing(array $row): ?bool {
    if (!array_key_exists('current_session_count',$row) && !array_key_exists('current_schedule_count',$row)) return null;
    return (int)($row['current_session_count'] ?? 0) + (int)($row['current_schedule_count'] ?? 0) === 0;
}
