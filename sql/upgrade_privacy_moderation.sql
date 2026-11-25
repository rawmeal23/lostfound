-- CHANGE: Private identifying details for found items, and a table for login attempts.
-- Run this ONCE in phpMyAdmin (SQL tab) on an existing database, BEFORE using the new pages.
-- It keeps all existing data.
USE lostfound;

-- Found items: details only the admin can see (serial number, marks, contents).
ALTER TABLE items
  ADD COLUMN private_details TEXT NULL AFTER description;

-- Failed login tries, so wrong guesses can be limited per school ID and per computer.
CREATE TABLE IF NOT EXISTS login_attempts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  identifier VARCHAR(120) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_login_identifier (identifier, attempted_at),
  INDEX idx_login_ip (ip_address, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
