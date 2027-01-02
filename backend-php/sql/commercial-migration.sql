-- Softener Lab — module commercial (EUR uniquement).
-- À importer une seule fois dans phpMyAdmin, sur la base du site.
-- Ne modifie ni les statuts existants de `orders`, ni les tables des formations.

CREATE TABLE IF NOT EXISTS order_quotes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  version INT NOT NULL DEFAULT 1,
  amount_eur DECIMAL(12,2) NOT NULL,
  delivery_days SMALLINT UNSIGNED DEFAULT NULL,
  conditions TEXT DEFAULT NULL,
  payment_mode ENUM('full','deposit') NOT NULL DEFAULT 'full',
  deposit_amount_eur DECIMAL(12,2) DEFAULT NULL,
  status ENUM('draft','sent','accepted','refused','expired') NOT NULL DEFAULT 'draft',
  expires_at DATE DEFAULT NULL,
  sent_at DATETIME DEFAULT NULL,
  responded_at DATETIME DEFAULT NULL,
  accepted_version INT DEFAULT NULL,
  response_note VARCHAR(1000) DEFAULT NULL,
  created_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_order_quotes_order (order_id),
  CONSTRAINT fk_order_quotes_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_order_quotes_admin FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_quote_versions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  quote_id INT NOT NULL,
  version INT NOT NULL,
  amount_eur DECIMAL(12,2) NOT NULL,
  delivery_days SMALLINT UNSIGNED DEFAULT NULL,
  conditions TEXT DEFAULT NULL,
  payment_mode ENUM('full','deposit') NOT NULL,
  deposit_amount_eur DECIMAL(12,2) DEFAULT NULL,
  expires_at DATE DEFAULT NULL,
  created_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_quote_version (quote_id, version),
  CONSTRAINT fk_quote_versions_quote FOREIGN KEY (quote_id) REFERENCES order_quotes(id) ON DELETE CASCADE,
  CONSTRAINT fk_quote_versions_admin FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_payments (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  quote_id INT NOT NULL,
  payment_type ENUM('full','deposit','balance') NOT NULL,
  amount_eur DECIMAL(12,2) NOT NULL,
  payment_url VARCHAR(2000) NOT NULL,
  status ENUM('pending','received','cancelled') NOT NULL DEFAULT 'pending',
  note VARCHAR(1000) DEFAULT NULL,
  created_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  received_at DATETIME DEFAULT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_order_payments_order (order_id, created_at),
  CONSTRAINT fk_order_payments_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  CONSTRAINT fk_order_payments_quote FOREIGN KEY (quote_id) REFERENCES order_quotes(id) ON DELETE CASCADE,
  CONSTRAINT fk_order_payments_admin FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
