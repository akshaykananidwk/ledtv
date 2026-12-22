-- 2.10.9 Ad tracking (core/AdTracking.php, docs/modules/ad_tracking.md).
-- Where a customer came from (utm_* / gclid / fbclid), saved at sign-up, copied to the customer and to every invoice.
-- ad_client: pseudonymous browser ids for the ad platforms (GA client id, Meta _fbp / _fbc) + the visitor's cookie
-- consent at sign-up. Never a name, phone or e-mail.
ALTER TABLE signups ADD COLUMN utm_source VARCHAR(100) NULL;
ALTER TABLE signups ADD COLUMN utm_medium VARCHAR(100) NULL;
ALTER TABLE signups ADD COLUMN utm_campaign VARCHAR(150) NULL;
ALTER TABLE signups ADD COLUMN gclid VARCHAR(255) NULL;
ALTER TABLE signups ADD COLUMN fbclid VARCHAR(255) NULL;
ALTER TABLE signups ADD COLUMN ad_client JSON NULL;
ALTER TABLE hotels ADD COLUMN utm_source VARCHAR(100) NULL;
ALTER TABLE hotels ADD COLUMN utm_medium VARCHAR(100) NULL;
ALTER TABLE hotels ADD COLUMN utm_campaign VARCHAR(150) NULL;
ALTER TABLE hotels ADD COLUMN gclid VARCHAR(255) NULL;
ALTER TABLE hotels ADD COLUMN fbclid VARCHAR(255) NULL;
ALTER TABLE hotels ADD COLUMN ad_client JSON NULL;
ALTER TABLE invoices ADD COLUMN utm_source VARCHAR(100) NULL;
ALTER TABLE invoices ADD COLUMN utm_medium VARCHAR(100) NULL;
ALTER TABLE invoices ADD COLUMN utm_campaign VARCHAR(150) NULL;
ALTER TABLE invoices ADD COLUMN gclid VARCHAR(255) NULL;
ALTER TABLE invoices ADD COLUMN fbclid VARCHAR(255) NULL;

-- One row per (event, invoice number, ad platform): a plan payment is sent at most once per invoice number,
-- also when the invoice is marked unpaid and paid again.
CREATE TABLE IF NOT EXISTS ad_conversions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  event VARCHAR(30) NOT NULL,
  ref VARCHAR(100) NOT NULL,
  channel VARCHAR(20) NOT NULL,
  hotel_id INT UNSIGNED NULL,
  value DECIMAL(12,2) NULL,
  currency CHAR(3) NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'pending',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at DATETIME NULL,
  UNIQUE KEY uq_ad_conversions (event, ref, channel),
  KEY idx_ad_conversions_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
