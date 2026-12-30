-- Staging-first additive migration. Apply only after reviewing existing DB schema.
-- Password hashes are never stored here; account_proof binds pending request to current credentials.
CREATE TABLE IF NOT EXISTS bh_login_email_changes (
  request_id CHAR(32) NOT NULL PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL UNIQUE,
  old_email VARCHAR(190) NOT NULL,
  new_email VARCHAR(190) NOT NULL,
  account_proof CHAR(64) NOT NULL,
  old_token_hash CHAR(64) NOT NULL,
  new_token_hash CHAR(64) NOT NULL,
  old_confirmed_at DATETIME NULL,
  new_confirmed_at DATETIME NULL,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_email_change_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
