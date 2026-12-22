-- Listing Monitor listing-specific web research history.
-- Additive only; research remains disabled until explicitly enabled after staging acceptance.
CREATE TABLE IF NOT EXISTS bh_listing_monitor_research_history (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  activity_id BIGINT UNSIGNED NOT NULL,
  finding_id BIGINT UNSIGNED NULL,
  field_name VARCHAR(80) NOT NULL,
  search_query VARCHAR(1000) NOT NULL,
  outcome VARCHAR(40) NOT NULL,
  suggested_value VARCHAR(1200) NULL,
  source_url VARCHAR(1000) NULL,
  evidence MEDIUMTEXT NULL,
  checked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_monitor_research_activity_field (activity_id, field_name, checked_at),
  KEY idx_monitor_research_finding (finding_id),
  KEY idx_monitor_research_outcome (outcome, checked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO bh_listing_checker_settings (setting_key, setting_value) VALUES
  ('listing_research_enabled','0'),
  ('listing_research_paused','0'),
  ('listing_research_batch_size','10'),
  ('listing_research_max_runtime_seconds','120');
