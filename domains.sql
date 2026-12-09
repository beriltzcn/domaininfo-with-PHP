SET NAMES utf8mb4;

-- Safe for repeated imports: existing tables and their data are preserved.
-- This creates the initial schema only; it does not migrate existing columns.
CREATE TABLE IF NOT EXISTS domains (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  domain VARCHAR(255) NOT NULL,
  reg_ad TEXT NULL,
  reg_email VARCHAR(320) NULL,
  reg_phone VARCHAR(64) NULL,
  reg_adres TEXT NULL,
  domain_expire VARCHAR(64) NULL,
  dt_add DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_domains_domain (domain),
  KEY idx_domains_dt_add (dt_add)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
