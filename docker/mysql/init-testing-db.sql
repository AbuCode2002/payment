-- Separate schema for the test suite so `php artisan test` never wipes the
-- database you have been clicking through manually.
CREATE DATABASE IF NOT EXISTS payments_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON payments_testing.* TO 'payments'@'%';
FLUSH PRIVILEGES;
