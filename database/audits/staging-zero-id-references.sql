-- READ ONLY. Select verified STAGING schema. Tables/columns observed in staging metadata.
-- Counts only. Do not treat zero-valued organiser references as ownership proof;
-- slot_id is a potential relationship, not a confirmed legacy session foreign key.
-- Also review declared FKs and polymorphic/JSON references before any repair.
SELECT 'Activities' AS area, COUNT(*) AS zero_references
FROM bh_activities WHERE organiser_id=0
UNION ALL
SELECT 'Leader invitations', COUNT(*)
FROM bh_csv_leader_invitations WHERE organiser_id=0
UNION ALL
SELECT 'Businesses', COUNT(*)
FROM bh_directory_businesses WHERE organiser_id=0
UNION ALL
SELECT 'Childcare', COUNT(*)
FROM bh_directory_childcare WHERE organiser_id=0
UNION ALL
SELECT 'Events', COUNT(*)
FROM bh_directory_events WHERE organiser_id=0
UNION ALL
SELECT 'Places', COUNT(*)
FROM bh_directory_places WHERE organiser_id=0
UNION ALL
SELECT 'Record revisions', COUNT(*)
FROM bh_directory_record_revisions WHERE organiser_id=0
UNION ALL
SELECT 'School clubs', COUNT(*)
FROM bh_directory_school_clubs WHERE organiser_id=0
UNION ALL
SELECT 'Leader expertise', COUNT(*)
FROM bh_leader_expertise WHERE organiser_id=0
UNION ALL
SELECT 'Leader messages', COUNT(*)
FROM bh_leader_messages WHERE organiser_id=0
UNION ALL
SELECT 'Assignment emails', COUNT(*)
FROM bh_listing_assignment_email_log WHERE organiser_id=0
UNION ALL
SELECT 'Welcome messages', COUNT(*)
FROM bh_listing_assignment_welcome_log WHERE organiser_id=0
UNION ALL
SELECT 'Listing claims', COUNT(*)
FROM bh_listing_claims WHERE organiser_id=0
UNION ALL
SELECT 'Notification slots', COUNT(*)
FROM bh_push_notifications WHERE slot_id=0;
