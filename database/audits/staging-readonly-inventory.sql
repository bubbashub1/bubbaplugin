-- Bubba Hub staging schema inventory (read-only metadata only).
-- First select the verified STAGING database in your database console.
-- You may also use this against another explicitly authorised database, but
-- compare the two outputs separately. Does not select or modify application rows.
-- No USE, DDL, DML, settings changes, credentials, or record contents.
SELECT DATABASE() AS selected_database, VERSION() AS server_version;

-- Tables, engines and approximate counts (TABLE_ROWS can be an estimate).
SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_ROWS AS approximate_rows
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME REGEXP '(^|_)bh(_|3_)|(^|_)activities$|(^|_)users$|(^|_)usermeta$'
ORDER BY TABLE_NAME;

-- Column types (including enum definitions), nullability and key indication.
-- Defaults are intentionally omitted to avoid revealing any stored default values.
SELECT TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME REGEXP '(^|_)bh(_|3_)|(^|_)activities$|(^|_)users$|(^|_)usermeta$'
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- Actual primary and secondary index definitions, not inferred relationships.
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME REGEXP '(^|_)bh(_|3_)|(^|_)activities$|(^|_)users$|(^|_)usermeta$'
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- Real declared foreign keys and delete/update behavior. Empty result is valid.
SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION, k.COLUMN_NAME,
       k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.UPDATE_RULE, r.DELETE_RULE
FROM information_schema.KEY_COLUMN_USAGE k
LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS r
  ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
 AND r.TABLE_NAME = k.TABLE_NAME
 AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
WHERE k.TABLE_SCHEMA = DATABASE()
  AND k.REFERENCED_TABLE_NAME IS NOT NULL
  AND k.TABLE_NAME REGEXP '(^|_)bh(_|3_)|(^|_)activities$|(^|_)users$|(^|_)usermeta$'
ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION;
