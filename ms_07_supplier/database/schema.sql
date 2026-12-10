CREATE DATABASE IF NOT EXISTS db_supplier
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE db_supplier;

CREATE TABLE IF NOT EXISTS suppliers (
  id CHAR(36) NOT NULL PRIMARY KEY,
  code VARCHAR(64) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  contact VARCHAR(255) NULL,
  address TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS supplier_products (
  id CHAR(36) NOT NULL PRIMARY KEY,
  supplier_id CHAR(36) NOT NULL,
  commodity_id VARCHAR(128) NOT NULL,
  price DECIMAL(14,2) NOT NULL,
  lead_time_days INT UNSIGNED NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_supplier_product (supplier_id, commodity_id),
  INDEX idx_supplier_product_commodity (commodity_id),
  CONSTRAINT chk_supplier_product_price CHECK (price >= 0),
  CONSTRAINT fk_supplier_product_supplier FOREIGN KEY (supplier_id)
    REFERENCES suppliers(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS purchase_orders (
  id CHAR(36) NOT NULL PRIMARY KEY,
  po_number VARCHAR(64) NOT NULL UNIQUE,
  supplier_id CHAR(36) NOT NULL,
  warehouse_id CHAR(36) NULL,
  purchase_request_id VARCHAR(128) NOT NULL UNIQUE,
  status ENUM('CREATED', 'CONFIRMED', 'SHIPPED', 'DELIVERED', 'CANCELLED')
    NOT NULL DEFAULT 'CREATED',
  total DECIMAL(14,2) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_purchase_orders_supplier_status (supplier_id, status, created_at),
  CONSTRAINT chk_purchase_order_total CHECK (total >= 0),
  CONSTRAINT fk_purchase_order_supplier FOREIGN KEY (supplier_id)
    REFERENCES suppliers(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS purchase_order_items (
  id CHAR(36) NOT NULL PRIMARY KEY,
  purchase_order_id CHAR(36) NOT NULL,
  commodity_id VARCHAR(128) NOT NULL,
  warehouse_id CHAR(36) NULL,
  quantity INT UNSIGNED NOT NULL,
  unit_price DECIMAL(14,2) NOT NULL,
  INDEX idx_po_items_order (purchase_order_id),
  INDEX idx_po_items_warehouse (warehouse_id),
  CONSTRAINT chk_purchase_order_item_quantity CHECK (quantity > 0),
  CONSTRAINT chk_purchase_order_item_price CHECK (unit_price >= 0),
  CONSTRAINT fk_purchase_order_item_order FOREIGN KEY (purchase_order_id)
    REFERENCES purchase_orders(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS processed_events (
  event_id VARCHAR(128) NOT NULL PRIMARY KEY,
  event_type VARCHAR(100) NOT NULL,
  processed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS outbox_events (
  id CHAR(36) NOT NULL PRIMARY KEY,
  event_type VARCHAR(100) NOT NULL,
  payload JSON NOT NULL,
  status ENUM('PENDING', 'SENT') NOT NULL DEFAULT 'PENDING',
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  available_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_until TIMESTAMP NULL,
  last_error VARCHAR(1000) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_at TIMESTAMP NULL,
  INDEX idx_outbox_pending (status, available_at, locked_until)
) ENGINE=InnoDB;
