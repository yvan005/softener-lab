-- Schéma de base de données — Softener Lab
-- À importer via phpMyAdmin dans le panneau InfinityFree

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(150) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  is_verified TINYINT(1) NOT NULL DEFAULT 0,
  verification_token VARCHAR(64) DEFAULT NULL,
  verification_token_expires DATETIME DEFAULT NULL,
  failed_attempts INT NOT NULL DEFAULT 0,
  locked_until DATETIME DEFAULT NULL,
  reset_token VARCHAR(64) DEFAULT NULL,
  reset_token_expires DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Migration pour une base déjà existante (si la table `users` a été créée
-- avant l'ajout de ces colonnes) : ces instructions ne font rien si les
-- colonnes existent déjà.
ALTER TABLE users ADD COLUMN IF NOT EXISTS verification_token_expires DATETIME DEFAULT NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS failed_attempts INT NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN IF NOT EXISTS locked_until DATETIME DEFAULT NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS reset_token VARCHAR(64) DEFAULT NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS reset_token_expires DATETIME DEFAULT NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS last_login_at DATETIME DEFAULT NULL;

CREATE TABLE IF NOT EXISTS trainings (
  id INT AUTO_INCREMENT PRIMARY KEY,
  slug VARCHAR(100) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  description VARCHAR(255) DEFAULT NULL,
  price_eur DECIMAL(8,2) NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS purchases (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  training_id INT NOT NULL,
  status ENUM('pending','paid') NOT NULL DEFAULT 'pending',
  purchased_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (training_id) REFERENCES trainings(id) ON DELETE CASCADE
);

-- Catalogue de départ, reprend les formations de formations.html
INSERT INTO trainings (slug, name, description, price_eur) VALUES
('photoshop-fondamentaux', 'Photoshop — Fondamentaux', 'Retouche, montages, exports web et impression', 0),
('indesign-mise-en-page', 'InDesign — Mise en page', 'Brochures, catalogues, gabarits réutilisables', 0),
('montage-video', 'Montage vidéo', 'Rythme, étalonnage, export multi-plateformes', 0),
('cybersecurite-bases', 'Cybersécurité — Les bases', 'Hygiène numérique, phishing, sauvegardes', 0),
('cybersecurite-audit', 'Cybersécurité — Audit & pentest', 'Méthodologie d''audit, tests d''intrusion encadrés', 0);


-- Commandes de services (design, développement, cybersécurité, flyers…), hors formations.
-- Statuts : pending (reçue) -> in_progress (en cours) -> delivered (livrée), ou cancelled (annulée).
-- Cette table est aussi créée automatiquement par l'espace membre si elle est absente.
CREATE TABLE IF NOT EXISTS orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  category VARCHAR(30) NOT NULL,
  service VARCHAR(100) NOT NULL,
  title VARCHAR(150) NOT NULL,
  brief TEXT NOT NULL,
  deadline DATE DEFAULT NULL,
  status ENUM('pending','in_progress','delivered','cancelled') NOT NULL DEFAULT 'pending',
  admin_note TEXT DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

-- Migration si la table `orders` existait déjà sans le message de l'admin au membre
-- (ajoutée aussi automatiquement par l'espace membre) :
ALTER TABLE orders ADD COLUMN IF NOT EXISTS admin_note TEXT DEFAULT NULL;

-- Historique des commandes (une ligne par création ou changement de statut/message).
-- Alimente le petit journal affiché sur /order.php et /admin-order.php.
-- Cette table est aussi créée automatiquement par l'espace membre si elle est absente.
CREATE TABLE IF NOT EXISTS order_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  status ENUM('pending','in_progress','delivered','cancelled') NOT NULL,
  note TEXT DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE CASCADE,
  INDEX idx_order_events_order (order_id, created_at)
);

-- Annonces diffusées par l'admin à tous les membres (historique).
-- Cette table est aussi créée automatiquement par l'espace membre si elle est absente.
CREATE TABLE IF NOT EXISTS announcements (
  id INT AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(150) NOT NULL,
  message VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

-- Notifications internes des membres (cloche + page dédiée).
-- Types : order_status, training_status, announcement, contact_visitor, admin_order, order_quote.
-- Cette table est aussi créée automatiquement par l'espace membre si elle est absente.
CREATE TABLE IF NOT EXISTS notifications (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  type VARCHAR(30) NOT NULL,
  title VARCHAR(150) NOT NULL,
  message VARCHAR(500) NOT NULL,
  link VARCHAR(190) DEFAULT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  INDEX idx_notifications_user (user_id, is_read, created_at)
);

-- Messages bruts envoyés par des visiteurs NON connectés depuis contact.html
-- (les demandes des membres connectés via ce même formulaire deviennent des
-- commandes dans `orders`, pas des lignes ici). Consultable sur
-- /admin-contact-messages.php. Cette table est aussi créée automatiquement par
-- l'espace membre si elle est absente.
CREATE TABLE IF NOT EXISTS contact_messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  email VARCHAR(190) NOT NULL,
  company VARCHAR(150) DEFAULT NULL,
  service VARCHAR(100) DEFAULT NULL,
  message TEXT NOT NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_contact_messages_read (is_read, created_at)
);

-- Module devis et paiements (migration autonome : commercial-migration.sql).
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
