-- Optional OpenAI evidence analysis; safe for existing installations.
-- No API key is stored in MySQL. Configure OPENAI_API_KEY in the server environment.
INSERT IGNORE INTO bh_listing_checker_settings (setting_key, setting_value)
VALUES ('research_ai_enabled', '0');
