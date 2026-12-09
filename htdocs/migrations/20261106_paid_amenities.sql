-- Run once through phpMyAdmin SQL or your database client. Safe to repeat.
-- Existing bookings, prices, payments and stock are not modified.
CREATE TABLE IF NOT EXISTS reserva_amenity_requests (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    reservation_id INT NOT NULL,
    user_id INT NOT NULL,
    addon_id INT NOT NULL,
    item_name VARCHAR(150) NOT NULL,
    price_unit VARCHAR(50) NOT NULL,
    quantity INT NOT NULL,
    periods INT NOT NULL DEFAULT 1,
    unit_price DECIMAL(12,2) NOT NULL,
    subtotal DECIMAL(12,2) NOT NULL,
    tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    total_amount DECIMAL(12,2) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'requested',
    notes TEXT NULL,
    request_key CHAR(64) NOT NULL,
    accepted_by INT NULL,
    updated_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    accepted_at DATETIME NULL,
    delivered_at DATETIME NULL,
    cancelled_at DATETIME NULL,
    UNIQUE KEY amenity_request_key (request_key),
    KEY amenity_reservation (reservation_id, status),
    KEY amenity_queue (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
