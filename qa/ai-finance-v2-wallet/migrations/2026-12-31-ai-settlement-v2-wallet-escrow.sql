-- V2 wallet escrow: strictly additive. Do not execute in production without
-- verifying the physical ledger schema and completing activation gates.
-- Legacy BIGINT wallet amounts remain whole MAGIC. Minor amounts represent
-- 1/1000 MAGIC (one toman in the proposed price policy).
-- Foreign keys are deliberately restricted to tables created by this migration.
-- Legacy identifiers are bound and validated under lock by the runtime.
CREATE TABLE IF NOT EXISTS ai_settlement_v2_wallet_accounts (
    wallet_id BIGINT UNSIGNED NOT NULL,
    subject_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    liquid_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
    held_minor BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (wallet_id),
    UNIQUE KEY uq_ai_v2_wallet_subject_product (subject_id, product_id),
    CONSTRAINT chk_ai_v2_wallet_liquid_minor CHECK (liquid_minor <= 999)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_settlement_v2_wallet_holds (
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    wallet_id BIGINT UNSIGNED NOT NULL,
    quote_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    cap_minor BIGINT UNSIGNED NOT NULL,
    funded_whole BIGINT UNSIGNED NOT NULL,
    carry_used_minor BIGINT UNSIGNED NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actual_minor BIGINT UNSIGNED NULL,
    receipt_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    returned_whole BIGINT UNSIGNED NULL,
    funding_tx_id BIGINT UNSIGNED NULL,
    return_tx_id BIGINT UNSIGNED NULL,
    reserved_at DATETIME(3) NOT NULL,
    finished_at DATETIME(3) NULL,
    PRIMARY KEY (request_key),
    KEY idx_ai_v2_hold_wallet_status (wallet_id, status),
    CONSTRAINT fk_ai_v2_wallet_hold_account FOREIGN KEY (wallet_id)
        REFERENCES ai_settlement_v2_wallet_accounts (wallet_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_ai_v2_wallet_hold_status CHECK (status IN ('reserved','captured','released')),
    CONSTRAINT chk_ai_v2_wallet_hold_carry CHECK (carry_used_minor <= cap_minor AND carry_used_minor <= 999),
    CONSTRAINT chk_ai_v2_wallet_hold_actual CHECK (actual_minor IS NULL OR actual_minor <= cap_minor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_settlement_v2_wallet_journal (
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    transition VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    delta_wallet_whole BIGINT NOT NULL,
    delta_liquid_minor BIGINT NOT NULL,
    delta_held_minor BIGINT NOT NULL,
    delta_spent_minor BIGINT NOT NULL,
    ledger_tx_id BIGINT UNSIGNED NULL,
    created_at DATETIME(3) NOT NULL,
    PRIMARY KEY (request_key, transition),
    KEY idx_ai_v2_wallet_journal_ledger (ledger_tx_id),
    CONSTRAINT fk_ai_v2_wallet_journal_hold FOREIGN KEY (request_key)
        REFERENCES ai_settlement_v2_wallet_holds (request_key) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_ai_v2_wallet_journal_transition CHECK (transition IN ('reserve','capture','release'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
