-- READ ONLY. Select the independently verified staging schema in your console.
-- Aggregate counts, no record contents. No writes, key repairs or DDL.
SELECT 'Activities' AS area, COUNT(*) AS total,
       COUNT(id)-COUNT(DISTINCT id) AS duplicates,
       COALESCE(SUM(id IS NULL OR id=0),0) AS invalid_ids
FROM bh_activities
UNION ALL
SELECT 'Organisers', COUNT(*), COUNT(id)-COUNT(DISTINCT id), COALESCE(SUM(id IS NULL OR id=0),0) FROM bh_organisers
UNION ALL
SELECT 'Venues', COUNT(*), COUNT(id)-COUNT(DISTINCT id), COALESCE(SUM(id IS NULL OR id=0),0) FROM bh_venues
UNION ALL
SELECT 'Schedules', COUNT(*), COUNT(id)-COUNT(DISTINCT id), COALESCE(SUM(id IS NULL OR id=0),0) FROM bh_activity_schedules
UNION ALL
SELECT 'Sessions', COUNT(*), COUNT(id)-COUNT(DISTINCT id), COALESCE(SUM(id IS NULL OR id=0),0) FROM bh_sessions;
