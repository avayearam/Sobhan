-- STAGING CANDIDATE ONLY: do not run on production until schema/engine tests pass.
-- Additive shadow ledger. No ALTER/UPDATE/INSERT against any legacy wallet,
-- usage event, entry, payment, subscription or asset table.
-- All money fields here are versioned minor units: 1 minor = 1 toman (IRT),
-- and, under the proposed conversion, 1,000 minor = 1 MAGIC.
-- A shadow receipt is a financial observation, NEVER a wallet posting.
-- The names are intentionally distinct; no legacy application reads them.

CREATE TABLE IF NOT EXISTS ai_settlement_v2_shadow_quotes (
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    application_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject_public_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    service_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    route_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider_account_ref_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    policy_version VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    input_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    quote_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    estimate_minor BIGINT UNSIGNED NOT NULL,
    cap_minor BIGINT UNSIGNED NOT NULL,
    markup_bps INT UNSIGNED NOT NULL,
    created_at DATETIME(3) NOT NULL,
    expires_at DATETIME(3) NOT NULL,
    PRIMARY KEY (request_key),
    KEY idx_ai_v2_shadow_owner (application_code, subject_public_id, created_at),
    CONSTRAINT chk_ai_v2_shadow_quote_cap CHECK (estimate_minor <= cap_minor),
    CONSTRAINT chk_ai_v2_shadow_quote_ttl CHECK (expires_at > created_at),
    CONSTRAINT chk_ai_v2_shadow_quote_markup CHECK (markup_bps <= 100000)
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS ai_settlement_v2_shadow_receipts (
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider_account_ref_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider_receipt_ref_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    receipt_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    evidence_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    evidence_source VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider_cost_irt DECIMAL(24,6) NOT NULL,
    projected_charge_minor BIGINT UNSIGNED NOT NULL,
    cap_decision VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider_settled_at DATETIME(3) NOT NULL,
    observed_at DATETIME(3) NOT NULL,
    PRIMARY KEY (request_key),
    UNIQUE KEY uq_ai_v2_shadow_provider_receipt (provider_account_ref_hash, provider_receipt_ref_hash),
    CONSTRAINT fk_ai_v2_shadow_quote FOREIGN KEY (request_key)
        REFERENCES ai_settlement_v2_shadow_quotes (request_key),
    CONSTRAINT chk_ai_v2_shadow_cost_nonnegative CHECK (provider_cost_irt >= 0),
    CONSTRAINT chk_ai_v2_shadow_receipt_source CHECK (evidence_source = 'settled'),
    CONSTRAINT chk_ai_v2_shadow_cap_decision CHECK (cap_decision IN ('within_cap','over_cap'))
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_bin;

-- No data is inserted by this migration. Refund/reversal receipts and funded
-- carry belong to a subsequent, explicitly versioned and tested phase.
-- Verify table definitions and constraints in an isolated MariaDB instance,
-- including repeated application and duplicate receipt tests, before release.
