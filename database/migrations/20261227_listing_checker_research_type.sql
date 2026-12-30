-- Add an independent research run/finding type without changing live listings.
-- Apply once to databases that already have listing-checker-schema.sql installed.
ALTER TABLE bh_listing_check_runs
  MODIFY COLUMN check_type ENUM('health','discovery','research') NOT NULL;

ALTER TABLE bh_listing_check_findings
  MODIFY COLUMN check_type ENUM('health','discovery','research') NOT NULL;

INSERT IGNORE INTO bh_listing_checker_settings (setting_key, setting_value) VALUES
  ('research_enabled', '0'),
  ('research_paused', '0'),
  ('research_run_now', '0'),
  ('research_batch_size', '10');
