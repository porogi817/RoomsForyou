-- Необязательно. Только для локальной учебной БД, после регистрации
-- admin@example.com и назначения роли admin. Не запускать одновременно с API.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+03:00';
SET @demo_date = DATE_ADD(CURRENT_DATE(), INTERVAL 1 DAY);
SET @demo_start = TIMESTAMP(@demo_date, '16:00:00');
SET @demo_end = TIMESTAMP(@demo_date, '17:00:00');
START TRANSACTION;
INSERT INTO time_blocks (object_id, start_at, end_at, reason, created_by)
SELECT o.id, @demo_start, @demo_end, 'Техническое обслуживание (демо)', u.id
FROM objects o
JOIN users u ON u.email = 'admin@example.com' AND u.is_active = 1
JOIN roles r ON r.id = u.role_id AND r.name = 'admin'
WHERE o.name = 'Green Room' AND o.is_active = 1
AND NOT EXISTS (
    SELECT 1 FROM time_blocks b WHERE b.object_id = o.id
    AND b.start_at < @demo_end AND b.end_at > @demo_start
)
AND NOT EXISTS (
    SELECT 1 FROM bookings b WHERE b.object_id = o.id
    AND b.status IN ('pending','confirmed')
    AND b.start_at < @demo_end AND b.end_at > @demo_start
);
SET @demo_inserted = ROW_COUNT();
COMMIT;
SELECT @demo_date AS demo_date, @demo_inserted AS inserted_rows;
