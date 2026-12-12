-- RoomsForyou: полная схема MySQL/MariaDB.
-- Перед импортом создайте и выберите нужную базу данных (см. README).
-- Скрипт не удаляет существующие таблицы и данные.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS roles (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role_id INT UNSIGNED NOT NULL,
    full_name VARCHAR(150) NOT NULL,
    email VARCHAR(255) NOT NULL UNIQUE,
    phone VARCHAR(30),
    password_hash VARCHAR(255) NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS objects (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id INT UNSIGNED NOT NULL,
    name VARCHAR(150) NOT NULL UNIQUE,
    description TEXT NOT NULL,
    capacity INT UNSIGNED NOT NULL,
    area DECIMAL(8,2) NOT NULL,
    image VARCHAR(255) NOT NULL,
    equipment TEXT,
    rules TEXT,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_objects_capacity CHECK (capacity > 0),
    CONSTRAINT chk_objects_area CHECK (area > 0),
    KEY idx_objects_category_active (category_id, is_active),
    CONSTRAINT fk_objects_category FOREIGN KEY (category_id) REFERENCES categories(id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tariffs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    object_id INT UNSIGNED NOT NULL,
    name VARCHAR(100) NOT NULL,
    price_per_hour DECIMAL(10,2) NOT NULL,
    min_duration INT UNSIGNED NOT NULL DEFAULT 30,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE KEY uq_tariffs_object_name (object_id, name),
    UNIQUE KEY uq_tariffs_id_object (id, object_id),
    CONSTRAINT chk_tariffs_price CHECK (price_per_hour > 0),
    CONSTRAINT chk_tariffs_duration CHECK (min_duration > 0),
    CONSTRAINT fk_tariffs_object FOREIGN KEY (object_id) REFERENCES objects(id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS schedules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    object_id INT UNSIGNED NOT NULL,
    day_of_week TINYINT UNSIGNED NOT NULL,
    start_time TIME NOT NULL DEFAULT '09:00:00',
    end_time TIME NOT NULL DEFAULT '21:00:00',
    is_working BOOLEAN NOT NULL DEFAULT TRUE,
    UNIQUE KEY uq_schedules_object_day (object_id, day_of_week),
    CONSTRAINT chk_schedules_day CHECK (day_of_week BETWEEN 1 AND 7),
    CONSTRAINT chk_schedules_time CHECK (start_time < end_time),
    CONSTRAINT fk_schedules_object FOREIGN KEY (object_id) REFERENCES objects(id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS time_blocks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    object_id INT UNSIGNED NOT NULL,
    start_at DATETIME NOT NULL,
    end_at DATETIME NOT NULL,
    reason VARCHAR(255) NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_blocks_object_time (object_id, start_at, end_at),
    CONSTRAINT chk_blocks_time CHECK (start_at < end_at),
    CONSTRAINT fk_blocks_object FOREIGN KEY (object_id) REFERENCES objects(id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_blocks_creator FOREIGN KEY (created_by) REFERENCES users(id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bookings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    booking_number VARCHAR(50) NOT NULL UNIQUE,
    user_id INT UNSIGNED NOT NULL,
    object_id INT UNSIGNED NOT NULL,
    tariff_id INT UNSIGNED NOT NULL,
    start_at DATETIME NOT NULL,
    end_at DATETIME NOT NULL,
    guest_count INT UNSIGNED NOT NULL,
    contact_name VARCHAR(150) NOT NULL,
    contact_email VARCHAR(255) NOT NULL,
    contact_phone VARCHAR(30) NOT NULL,
    hourly_price DECIMAL(10,2) NOT NULL,
    total_price DECIMAL(12,2) NOT NULL,
    status ENUM('pending','confirmed','cancelled','completed') NOT NULL DEFAULT 'pending',
    comment TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_bookings_overlap (object_id, status, start_at, end_at),
    KEY idx_bookings_user_created (user_id, created_at),
    KEY idx_bookings_start (start_at),
    KEY idx_bookings_tariff_object (tariff_id, object_id),
    CONSTRAINT chk_bookings_time CHECK (start_at < end_at),
    CONSTRAINT chk_bookings_guests CHECK (guest_count > 0),
    CONSTRAINT chk_bookings_hourly CHECK (hourly_price > 0),
    CONSTRAINT chk_bookings_total CHECK (total_price > 0),
    CONSTRAINT fk_bookings_user FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_bookings_object FOREIGN KEY (object_id) REFERENCES objects(id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_bookings_tariff_object FOREIGN KEY (tariff_id, object_id)
        REFERENCES tariffs(id, object_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS booking_status_history (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    booking_id INT UNSIGNED NOT NULL,
    old_status ENUM('pending','confirmed','cancelled','completed') DEFAULT NULL,
    new_status ENUM('pending','confirmed','cancelled','completed') NOT NULL,
    changed_by INT UNSIGNED DEFAULT NULL,
    comment VARCHAR(255),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_history_booking_created (booking_id, created_at),
    CONSTRAINT fk_history_booking FOREIGN KEY (booking_id) REFERENCES bookings(id)
        ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_history_user FOREIGN KEY (changed_by) REFERENCES users(id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS action_logs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED DEFAULT NULL,
    action_type VARCHAR(100) NOT NULL,
    entity_type VARCHAR(100) NOT NULL,
    entity_id INT UNSIGNED DEFAULT NULL,
    description TEXT NOT NULL,
    result ENUM('success','error') NOT NULL DEFAULT 'success',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_logs_user (user_id),
    KEY idx_logs_created (created_at),
    KEY idx_logs_action (action_type),
    KEY idx_logs_entity (entity_type, entity_id),
    CONSTRAINT fk_logs_user FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
