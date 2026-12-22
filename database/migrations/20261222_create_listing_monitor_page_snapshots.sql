-- Listing Monitor page-content snapshots.
-- Additive only. Each row records the values extracted from an existing listing website.
-- This table is separate from availability history: HTTP health is not content-change evidence.
CREATE TABLE IF NOT EXISTS bh_listing_monitor_page_snapshots (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  activity_id BIGINT UNSIGNED NOT NULL,
  website_url VARCHAR(1000) NOT NULL,
  final_url VARCHAR(1000) NULL,
  outcome VARCHAR(40) NOT NULL,
  content_hash CHAR(64) NULL,
  extracted_fields MEDIUMTEXT NULL,
  evidence MEDIUMTEXT NULL,
  checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_monitor_page_activity_checked (activity_id, checked_at),
  KEY idx_monitor_page_url (activity_id, website_url(191), checked_at),
  KEY idx_monitor_page_hash (activity_id, content_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
