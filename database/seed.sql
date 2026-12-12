-- Начальные данные. Выполнять после schema.sql в той же базе.
-- Повторный запуск добавляет отсутствующие записи, не перезаписывая настройки.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
START TRANSACTION;

INSERT INTO roles (name) VALUES ('user'), ('admin')
ON DUPLICATE KEY UPDATE name = VALUES(name);

INSERT INTO categories (name) VALUES
    ('Переговорная'), ('Коворкинг'), ('Конференц-зал'),
    ('Фотостудия'), ('Кабинет'), ('Зал мероприятий')
ON DUPLICATE KEY UPDATE name = VALUES(name);

INSERT INTO objects (category_id, name, description, capacity, area, image, equipment, rules)
SELECT c.id, d.name, d.description, d.capacity, d.area, d.image, d.equipment, d.rules
FROM (
    SELECT 1 AS seq, 'Переговорная' AS category, 'Green Room' AS name,
        'Уютная переговорная для деловых встреч и командной работы.' AS description,
        8 AS capacity, 24 AS area, 'images/room1.jpg' AS image,
        'Wi-Fi, телевизор, кондиционер, доска, розетки' AS equipment,
        'Минимальная аренда 30 минут. Запрещено курение.' AS rules
    UNION ALL SELECT 2, 'Коворкинг', 'Creative Space', 'Современное пространство для работы и творчества.', 12, 48, 'images/room2.jpg', 'Wi-Fi, рабочие столы, розетки, кондиционер', 'Соблюдать тишину и поддерживать чистоту.'
    UNION ALL SELECT 3, 'Конференц-зал', 'Business Hall', 'Конференц-зал для презентаций и деловых мероприятий.', 30, 85, 'images/room3.jpg', 'Wi-Fi, проектор, экран, микрофон', 'Соблюдать правила использования оборудования.'
    UNION ALL SELECT 4, 'Фотостудия', 'Light Studio', 'Помещение для фото- и видеосъёмки.', 8, 40, 'images/room4.jpg', 'Освещение, фоны, розетки', 'Бережно относиться к оборудованию.'
    UNION ALL SELECT 5, 'Кабинет', 'Quiet Room', 'Небольшой кабинет для индивидуальной работы.', 2, 15, 'images/room5.jpg', 'Wi-Fi, стол, кресла, розетки', 'Соблюдать тишину.'
    UNION ALL SELECT 6, 'Зал мероприятий', 'Event Space', 'Просторный зал для мероприятий.', 50, 120, 'images/room6.jpg', 'Wi-Fi, проектор, столы, стулья', 'Соблюдать вместимость помещения и порядок.'
) d
JOIN categories c ON c.name = d.category
WHERE NOT EXISTS (SELECT 1 FROM objects o WHERE o.name = d.name)
ORDER BY d.seq;

INSERT INTO tariffs (object_id, name, price_per_hour, min_duration)
SELECT o.id, 'Стандартный',
    CASE o.name
        WHEN 'Green Room' THEN 800
        WHEN 'Creative Space' THEN 500
        WHEN 'Business Hall' THEN 2000
        WHEN 'Light Studio' THEN 1200
        WHEN 'Quiet Room' THEN 400
        WHEN 'Event Space' THEN 3000
    END, 30
FROM objects o
WHERE o.name IN ('Green Room','Creative Space','Business Hall','Light Studio','Quiet Room','Event Space')
AND NOT EXISTS (SELECT 1 FROM tariffs t WHERE t.object_id = o.id AND t.name = 'Стандартный')
ORDER BY o.id;

INSERT INTO schedules (object_id, day_of_week, start_time, end_time, is_working)
SELECT o.id, d.day_of_week, '09:00:00', '21:00:00', TRUE
FROM objects o
CROSS JOIN (
    SELECT 1 AS day_of_week UNION ALL SELECT 2 UNION ALL SELECT 3
    UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7
) d
WHERE o.name IN ('Green Room','Creative Space','Business Hall','Light Studio','Quiet Room','Event Space')
AND NOT EXISTS (
    SELECT 1 FROM schedules s WHERE s.object_id = o.id AND s.day_of_week = d.day_of_week
)
ORDER BY o.id, d.day_of_week;

COMMIT;
