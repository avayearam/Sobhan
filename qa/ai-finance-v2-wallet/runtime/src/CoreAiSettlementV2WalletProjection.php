<?php
declare(strict_types=1);

/**
 * Conservative product-availability gate for the dormant V2 escrow adapter.
 *
 * Caller MUST hold the current canonical subject and exact MAGIC wallet locks
 * in a READ COMMITTED transaction on the supplied PDO. Never use a second
 * connection or a cached product view. Legacy ledger values are whole MAGIC.
 * This class does not mutate anything and never transfers credit between
 * product buckets. Historical cross-bucket spending is a pilot exclusion,
 * not something this class attempts to repair or rewrite.
 */
final class CoreAiSettlementV2WalletProjection
{
    public static function intValue(mixed $v): int
    {
        if (PHP_INT_SIZE !== 8) {
            throw new DomainException('ai_v2_ledger_integer_platform');
        }
        if (is_int($v)) {
            if ($v < 0) {
                throw new DomainException('ai_v2_ledger_integer_invalid');
            }
            return $v;
        }
        if (!is_string($v) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $v)) {
            throw new DomainException('ai_v2_ledger_integer_invalid');
        }
        $max = (string) PHP_INT_MAX;
        if (strlen($v) > strlen($max) || (strlen($v) === strlen($max) && strcmp($v, $max) > 0)) {
            throw new DomainException('ai_v2_ledger_integer_overflow');
        }
        return (int) $v;
    }

    private static function positiveId(mixed $v): int
    {
        $id = self::intValue($v);
        if ($id === 0) {
            throw new DomainException('ai_v2_ledger_id_invalid');
        }
        return $id;
    }

    private static function sum(int $a, int $b): int
    {
        if ($a < 0 || $b < 0 || $a > PHP_INT_MAX - $b) {
            throw new DomainException('ai_v2_ledger_amount_overflow');
        }
        return $a + $b;
    }

    private static function statement(PDO $db, string $sql, array $params): PDOStatement
    {
        $st = $db->prepare($sql);
        if (!$st || !$st->execute($params)) {
            throw new DomainException('ai_v2_ledger_read_failed');
        }
        return $st;
    }

    private static function single(PDO $db, string $sql, array $params, string $error): array
    {
        $st = self::statement($db, $sql, $params);
        try {
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || $st->fetch(PDO::FETCH_ASSOC) !== false) {
                throw new DomainException($error);
            }
            return $row;
        } finally {
            $st->closeCursor();
        }
    }

    /** Strict integer comparison for a signed ledger entry; no float casts. */
    private static function signedMatches(mixed $v, int $expected): bool
    {
        if (is_int($v)) {
            return $v === $expected;
        }
        return is_string($v) && $v === (string) $expected;
    }

    /**
     * Classify independently known provenance. A conflicting known label is
     * rejected instead of silently relying on join or CASE precedence. A
     * wholly unclassified credit can remain quarantined, but cannot fund AI
     * or any debit (historical fallback may have spent it across products).
     */
    private static function bucket(array $row): string
    {
        $labels = [];
        $knownApp = match ($row['app_code']) {
            'magic_ai' => 'magic_ai',
            'msm_site', 'msm_admin' => 'msm',
            default => null,
        };
        if ($row['source_application_id'] !== null) {
            self::positiveId($row['source_application_id']);
            if ($row['app_id'] === null || !is_string($row['app_code']) || $row['app_code'] === '') {
                throw new DomainException('ai_v2_ledger_application_missing');
            }
            if (self::positiveId($row['app_id']) !== self::positiveId($row['source_application_id'])) {
                throw new DomainException('ai_v2_ledger_application_missing');
            }
        }
        if ($knownApp !== null) {
            $labels[] = $knownApp;
        }
        // A payment link is authoritative only when it resolves completely.
        if ($row['reference_type'] === 'payment') {
            if (!is_string($row['reference_id']) || $row['reference_id'] === '' ||
                $row['payment_public_id'] !== $row['reference_id'] || $row['payment_order_id'] === null ||
                $row['order_id'] === null || $row['order_product_id'] === null ||
                $row['payment_product_id'] === null || $row['payment_product_code'] === null ||
                self::positiveId($row['payment_order_id']) !== self::positiveId($row['order_id']) ||
                self::positiveId($row['order_product_id']) !== self::positiveId($row['payment_product_id'])) {
                throw new DomainException('ai_v2_ledger_payment_provenance_missing');
            }
            $paymentCode = $row['payment_product_code'];
            if (!in_array($paymentCode, ['magic_ai', 'msm'], true)) {
                throw new DomainException('ai_v2_ledger_product_unrecognized');
            }
            $labels[] = $paymentCode;
        }
        $source = $row['source_table'];
        if (in_array($source, ['content_publish', 'usage_event'], true) || $row['reference_type'] === 'content_publish') {
            $labels[] = 'msm';
        }
        if (is_string($source) && str_starts_with($source, 'prompt_')) {
            $labels[] = 'magic_ai';
        }
        // The current ledger's published V2 escrow postings are AI-scoped
        // via source_application_id=magic_ai; provenance is checked above.
        $labels = array_values(array_unique($labels));
        if (count($labels) > 1) {
            throw new DomainException('ai_v2_ledger_provenance_conflict');
        }
        if ($labels === []) {
            if ($row['direction'] !== 'credit') {
                throw new DomainException('ai_v2_ledger_unclassified_debit');
            }
            return 'unclassified';
        }
        return $labels[0];
    }

    /**
     * @return array{physical_available:int,product_available:int,product_balance:int,product_reserved:int}
     */
    public static function available(PDO $db, array $wallet, int $subjectId, int $productId): array
    {
        if (!$db->inTransaction()) {
            throw new DomainException('ai_v2_ledger_transaction_required');
        }
        self::positiveId($subjectId);
        self::positiveId($productId);
        $walletId = self::positiveId($wallet['id'] ?? null);
        $balance = self::intValue($wallet['balance'] ?? null);
        $reserved = self::intValue($wallet['reserved_balance'] ?? null);
        if (($wallet['status'] ?? null) !== 'active' || $reserved > $balance) {
            throw new DomainException('ai_v2_ledger_wallet_inconsistent');
        }
        // Defense in depth: the supplied snapshot must name the same locked
        // active MAGIC wallet. Identity and value checks never use a global
        // or separate-connection projection.
        $current = self::single($db,
            "SELECT w.id,w.subject_id,w.asset_id,w.balance,w.reserved_balance,w.status,
                    a.code AS asset_code,a.status AS asset_status
             FROM wallets w LEFT JOIN credit_assets a ON a.id=w.asset_id WHERE w.id=?",
            [$walletId], 'ai_v2_ledger_wallet_missing');
        if (self::positiveId($current['id']) !== $walletId ||
            self::positiveId($current['subject_id']) !== $subjectId ||
            self::intValue($current['balance']) !== $balance ||
            self::intValue($current['reserved_balance']) !== $reserved ||
            $current['status'] !== 'active' || $current['asset_code'] !== 'MAGIC' || $current['asset_status'] !== 'active') {
            throw new DomainException('ai_v2_ledger_wallet_inconsistent');
        }
        $assetId = self::positiveId($current['asset_id']);
        $product = self::single($db,
            "SELECT id,code,status FROM products WHERE code='magic_ai'",
            [], 'ai_v2_ledger_product_missing');
        if (self::positiveId($product['id']) !== $productId || $product['code'] !== 'magic_ai' || $product['status'] !== 'active') {
            throw new DomainException('ai_v2_ledger_product_inconsistent');
        }

        $buckets = ['magic_ai' => 0, 'msm' => 0, 'unclassified' => 0];
        // Mirror legacy chronological replay ordering, not physical insertion
        // order: backdated imports are part of existing product view semantics.
        // Any historical debit that would require a donor is excluded.
        $st = self::statement($db,
            "SELECT wt.id,wt.wallet_id,wt.amount,wt.direction,wt.status,wt.occurred_at,
                    wt.source_application_id,wt.source_table,wt.reference_type,wt.reference_id,
                    (wt.occurred_at > UTC_TIMESTAMP(3)) AS future_tx,
                    a.id AS app_id,a.code AS app_code,
                    p.public_id AS payment_public_id,p.order_id AS payment_order_id,
                    o.id AS order_id,o.product_id AS order_product_id,
                    pr.id AS payment_product_id,pr.code AS payment_product_code,
                    we.id AS entry_id,we.wallet_id AS entry_wallet_id,we.asset_id AS entry_asset_id,
                    we.amount AS entry_amount,we.direction AS entry_direction,
                    we.signed_amount AS entry_signed_amount,we.balance_after AS entry_balance_after
             FROM wallet_transactions wt
             LEFT JOIN applications a ON a.id=wt.source_application_id
             LEFT JOIN payments p ON wt.reference_type='payment' AND p.public_id=wt.reference_id
             LEFT JOIN orders o ON o.id=p.order_id
             LEFT JOIN products pr ON pr.id=o.product_id
             LEFT JOIN wallet_entries we ON we.transaction_id=wt.id
             WHERE wt.wallet_id=? AND wt.status='posted'
             ORDER BY wt.occurred_at,wt.id", [$walletId]);
        $lastId = null;
        try {
            while (($row = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
                $id = self::positiveId($row['id']);
                // Any duplicate join result (entry/payment/product/app) has the
                // same ordered (occurred_at,id) as its sibling; never count twice.
                if ($lastId === $id) {
                    throw new DomainException('ai_v2_ledger_duplicate_join');
                }
                $lastId = $id;
                if (self::positiveId($row['wallet_id']) !== $walletId || $row['status'] !== 'posted' ||
                    !is_string($row['occurred_at']) || $row['occurred_at'] === '' || str_starts_with($row['occurred_at'], '0000-') ||
                    self::intValue($row['future_tx']) !== 0) {
                    throw new DomainException('ai_v2_ledger_transaction_invalid');
                }
                $amount = self::intValue($row['amount']);
                if (!in_array($row['direction'], ['credit','debit'], true)) {
                    throw new DomainException('ai_v2_ledger_direction_invalid');
                }
                if ($row['entry_id'] === null || self::positiveId($row['entry_id']) < 1 ||
                    self::positiveId($row['entry_wallet_id']) !== $walletId || self::positiveId($row['entry_asset_id']) !== $assetId ||
                    self::intValue($row['entry_amount']) !== $amount || $row['entry_direction'] !== $row['direction'] ||
                    !self::signedMatches($row['entry_signed_amount'], $row['direction'] === 'credit' ? $amount : -$amount)) {
                    throw new DomainException('ai_v2_ledger_entry_inconsistent');
                }
                // Historical merge/backdated import can move entries without
                // rewriting their stored posting-time balance_after. Validate
                // it as an integer, but do not reinterpret historical values.
                self::intValue($row['entry_balance_after']);
                $bucket = self::bucket($row);
                if ($row['direction'] === 'credit') {
                    $buckets[$bucket] = self::sum($buckets[$bucket], $amount);
                } else {
                    if ($buckets[$bucket] < $amount) {
                        throw new DomainException('ai_v2_ledger_historical_cross_product');
                    }
                    $buckets[$bucket] -= $amount;
                }
            }
        } finally {
            $st->closeCursor();
        }
        $computed = self::sum(self::sum($buckets['magic_ai'], $buckets['msm']), $buckets['unclassified']);
        if ($computed !== $balance) {
            throw new DomainException('ai_v2_ledger_balance_mismatch');
        }

        // Existing legacy holds remain in the physical wallet; V2 funded
        // escrow is not included here because it was posted as an actual debit.
        // Reconcile ALL products' holds, then cap the AI product independently.
        $holds = ['magic_ai' => 0, 'msm' => 0];
        $st = self::statement($db,
            "SELECT ue.id,ue.product_id,ue.magic_cost,ue.status,p.id AS matched_product_id,p.code AS product_code
             FROM usage_events ue LEFT JOIN products p ON p.id=ue.product_id
             WHERE ue.subject_id=? AND ue.status='reserved' ORDER BY ue.id", [$subjectId]);
        $lastId = null;
        try {
            while (($row = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
                $id = self::positiveId($row['id']);
                if ($lastId === $id) {
                    throw new DomainException('ai_v2_ledger_duplicate_join');
                }
                $lastId = $id;
                $code = $row['product_code'];
                $holdProductId = self::positiveId($row['product_id']);
                if ($row['status'] !== 'reserved' || $row['matched_product_id'] === null ||
                    self::positiveId($row['matched_product_id']) !== $holdProductId ||
                    !in_array($code, ['magic_ai','msm'], true) || ($code === 'magic_ai' && $holdProductId !== $productId)) {
                    throw new DomainException('ai_v2_ledger_reservation_provenance_missing');
                }
                $holds[$code] = self::sum($holds[$code], self::intValue($row['magic_cost']));
            }
        } finally {
            $st->closeCursor();
        }
        if (self::sum($holds['magic_ai'], $holds['msm']) !== $reserved ||
            $holds['magic_ai'] > $buckets['magic_ai'] || $holds['msm'] > $buckets['msm']) {
            throw new DomainException('ai_v2_ledger_reservation_mismatch');
        }
        return [
            'physical_available' => $balance - $reserved,
            'product_available' => $buckets['magic_ai'] - $holds['magic_ai'],
            'product_balance' => $buckets['magic_ai'],
            'product_reserved' => $holds['magic_ai'],
        ];
    }
}
