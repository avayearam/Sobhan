-- SYNTHETIC SCHEMA FOR A DISPOSABLE TEST DATABASE ONLY.
-- Entirely fictional legacy tables; not a dump or copy of production DDL.
-- No customer identities, credentials, or data. Tests insert their own fixtures.
CREATE TABLE subjects (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    merged_into_subject_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (id), UNIQUE KEY uq_synthetic_subject_public (public_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    PRIMARY KEY (id), UNIQUE KEY uq_synthetic_app_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    PRIMARY KEY (id), UNIQUE KEY uq_synthetic_product_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE credit_assets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    PRIMARY KEY (id), UNIQUE KEY uq_synthetic_asset_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE wallets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    asset_id BIGINT UNSIGNED NOT NULL,
    balance BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reserved_balance BIGINT UNSIGNED NOT NULL DEFAULT 0,
    lifetime_credit BIGINT UNSIGNED NOT NULL DEFAULT 0,
    lifetime_debit BIGINT UNSIGNED NOT NULL DEFAULT 0,
    status VARCHAR(32) NOT NULL DEFAULT 'active',
    PRIMARY KEY (id), UNIQUE KEY uq_synthetic_wallet_public (public_id),
    UNIQUE KEY uq_synthetic_wallet_subject_asset (subject_id, asset_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE wallet_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    wallet_id BIGINT UNSIGNED NOT NULL,
    transaction_type VARCHAR(80) NOT NULL,
    status VARCHAR(32) NOT NULL DEFAULT 'posted',
    amount BIGINT UNSIGNED NOT NULL,
    direction VARCHAR(16) NOT NULL,
    source_application_id BIGINT UNSIGNED NULL,
    source_table VARCHAR(80) NULL,
    source_key VARCHAR(191) NULL,
    idempotency_key VARCHAR(191) NULL,
    reference_type VARCHAR(80) NULL,
    reference_id VARCHAR(191) NULL,
    description TEXT NULL,
    metadata_json JSON NULL,
    occurred_at DATETIME(3) NOT NULL,
    PRIMARY KEY (id), UNIQUE KEY uq_synthetic_transaction_public (public_id),
    UNIQUE KEY uq_synthetic_transaction_source (source_application_id, source_table, source_key),
    UNIQUE KEY uq_synthetic_transaction_idempotency (idempotency_key),
    KEY idx_synthetic_wallet_transaction (wallet_id, occurred_at, id),
    CONSTRAINT chk_synthetic_tx_direction CHECK (direction IN ('credit','debit'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE wallet_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_id BIGINT UNSIGNED NOT NULL,
    wallet_id BIGINT UNSIGNED NOT NULL,
    asset_id BIGINT UNSIGNED NOT NULL,
    direction VARCHAR(16) NOT NULL,
    amount BIGINT UNSIGNED NOT NULL,
    signed_amount BIGINT NOT NULL,
    balance_after BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id), UNIQUE KEY uq_synthetic_entry_tx_wallet (transaction_id, wallet_id),
    KEY idx_synthetic_entry_wallet (wallet_id, id),
    CONSTRAINT chk_synthetic_entry_direction CHECK (direction IN ('credit','debit'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE usage_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    subject_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    status VARCHAR(32) NOT NULL,
    magic_cost BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id), KEY idx_synthetic_usage_subject_product_status (subject_id, product_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE payments (
    public_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (public_id), KEY idx_synthetic_payment_order (order_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
