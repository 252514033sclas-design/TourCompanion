-- TourCompanion: Test Account Review & Cleanup Script
-- REVIEW ONLY — Do NOT run blindly in production.
-- Confirmed single admin account: id = 11 (NAGILAN R.K, is_admin = 1).

-- 1. Preview candidate test accounts before taking any action:
SELECT id, name, email, is_admin, created_at
FROM users
WHERE id IN (1, 2, 3, 6, 9, 10, 14, 16, 17)
ORDER BY id;

-- 2. Preview any dependent rows (chat_history, trips, audit) referencing these users:
SELECT 'user_queries' AS tbl, COUNT(*) AS row_count FROM user_queries WHERE user_id IN (1, 2, 3, 6, 9, 10, 14, 16, 17);

-- 3. Uncomment ONLY after verifying the SELECT output above and confirming none are needed:
-- START TRANSACTION;
-- DELETE FROM user_queries WHERE user_id IN (1, 2, 3, 6, 9, 10, 14, 16, 17);
-- DELETE FROM users WHERE id IN (1, 2, 3, 6, 9, 10, 14, 16, 17) AND is_admin = 0;
-- COMMIT;
