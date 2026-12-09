-- RESERVA short-stay migration. Select the existing hotel database before importing.
-- Repeatable on MySQL/MariaDB. Existing dates, totals and payment records are preserved.
CREATE TABLE IF NOT EXISTS reserva_stay_packages (id INT AUTO_INCREMENT PRIMARY KEY,name VARCHAR(100) NOT NULL,duration_hours INT NOT NULL,is_active TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS reserva_stay_package_rates (package_id INT NOT NULL,room_type VARCHAR(100) NOT NULL,price DECIMAL(10,2) NOT NULL,PRIMARY KEY(package_id,room_type),FOREIGN KEY(package_id) REFERENCES reserva_stay_packages(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS reserva_stay_payment_events (payment_id VARCHAR(100) PRIMARY KEY,reservation_id INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='stay_type'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `stay_type` VARCHAR(20) NOT NULL DEFAULT ''overnight''');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='starts_at'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `starts_at` DATETIME NULL');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='ends_at'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `ends_at` DATETIME NULL');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='package_id'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `package_id` INT NULL');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='package_name'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `package_name` VARCHAR(100) NULL');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='duration_hours'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `duration_hours` INT NULL');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='room_rate_snapshot'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `room_rate_snapshot` DECIMAL(10,2) NULL');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='room_subtotal_snapshot'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `room_subtotal_snapshot` DECIMAL(10,2) NULL');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='cleaning_minutes'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `cleaning_minutes` INT NOT NULL DEFAULT 30');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='hold_expires_at'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `hold_expires_at` DATETIME NULL');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='needs_review'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `needs_review` TINYINT NOT NULL DEFAULT 0');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND COLUMN_NAME='paymongo_session_id'),'SELECT 1','ALTER TABLE reserva_reservations ADD COLUMN `paymongo_session_id` VARCHAR(255) NULL');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;

SET @reserva_ddl=IF(EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='reserva_reservations' AND INDEX_NAME='stay_room_interval'),'SELECT 1','CREATE INDEX stay_room_interval ON reserva_reservations(room_id,starts_at,ends_at)');
PREPARE reserva_stmt FROM @reserva_ddl; EXECUTE reserva_stmt; DEALLOCATE PREPARE reserva_stmt;
SET @reserva_checkin=COALESCE((SELECT setting_value FROM reserva_settings WHERE setting_key='checkin_time' LIMIT 1),'14:00');
SET @reserva_checkout=COALESCE((SELECT setting_value FROM reserva_settings WHERE setting_key='checkout_time' LIMIT 1),'12:00');
UPDATE reserva_reservations SET starts_at=COALESCE(starts_at,TIMESTAMP(check_in,@reserva_checkin)),ends_at=COALESCE(ends_at,TIMESTAMP(check_out,@reserva_checkout)) WHERE stay_type='overnight';
INSERT IGNORE INTO reserva_settings(setting_key,setting_value) VALUES('cleaning_minutes','30');
