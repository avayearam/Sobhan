<?php
declare(strict_types=1);

require_once __DIR__ . '/CoreAiSettlementV2Math.php';

/**
 * Isolated internal-only financial observation store. NOT registered as a route,
 * and NOT a wallet service. Never pass an unverified client-supplied receipt.
 * All table references belong to the new shadow ledger; no legacy writes.
 */
final class CoreAiSettlementV2ShadowStore
{
    public function __construct(private PDO $db)
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || (int)$db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new InvalidArgumentException('ai_shadow_mysql_exception_mode_required');
        }
    }

    private static function code(array $data, string $key, int $max = 64): string
    {
        $v = $data[$key] ?? null;
        if (!is_string($v) || strlen($v) > $max || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.:\/-]*\z/D', $v)) {
            throw new InvalidArgumentException('ai_shadow_invalid_' . $key);
        }
        return $v;
    }

    private static function hex(array $data, string $key, int $length = 64): string
    {
        $v = $data[$key] ?? null;
        if (!is_string($v) || strlen($v) !== $length || !preg_match('/\A[0-9a-f]+\z/D', $v)) {
            throw new InvalidArgumentException('ai_shadow_invalid_' . $key);
        }
        return $v;
    }

    private static function whole(array $data, string $key): int
    {
        $v = $data[$key] ?? null;
        if (!is_int($v)) throw new InvalidArgumentException('ai_shadow_invalid_' . $key);
        return CoreAiSettlementV2Math::assertMinor($v);
    }

    private static function date(array $data, string $key): string
    {
        $v = $data[$key] ?? null;
        if (!is_string($v) || strlen($v) !== 23) throw new InvalidArgumentException('ai_shadow_invalid_' . $key);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.v', $v, new DateTimeZone('UTC'));
        if ($d === false || $d->format('Y-m-d H:i:s.v') !== $v || substr($v, 0, 4) < '1000') {
            throw new InvalidArgumentException('ai_shadow_invalid_' . $key);
        }
        return $v;
    }

    private static function fingerprint(array $normalized): string
    {
        return hash('sha256', json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function tx(callable $fn): array
    {
        if ($this->db->inTransaction()) throw new LogicException('ai_shadow_nested_tx');
        $this->db->beginTransaction();
        try {
            $result = $fn();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function one(string $sql, array $params): ?array
    {
        $s = $this->db->prepare($sql);
        $s->execute($params);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    private function insert(string $sql, array $params): bool
    {
        try {
            $s = $this->db->prepare($sql);
            $s->execute($params);
            return true;
        } catch (PDOException $e) {
            if (($e->errorInfo[0] ?? null) === '23000' && (int)($e->errorInfo[1] ?? 0) === 1062) return false;
            throw $e;
        }
    }

    private static function app(array $data): string
    {
        // Initial pilot: this class is only for the trusted Magic AI adapter.
        $app = self::code($data, 'application_code');
        if ($app !== 'magic_ai') throw new InvalidArgumentException('ai_shadow_application_not_allowed');
        return $app;
    }

    /** Normalize an internally generated, immutable quote. No auth or DB side effect. */
    public static function normalizeQuote(array $data): array
    {
        $q = [
            'request_key' => self::hex($data, 'request_key', 32),
            'application_code' => self::app($data),
            'subject_public_id' => self::code($data, 'subject_public_id'),
            'service_code' => self::code($data, 'service_code'),
            'route_key' => self::code($data, 'route_key', 128),
            'provider_account_ref_hash' => self::hex($data, 'provider_account_ref_hash'),
            'policy_version' => self::code($data, 'policy_version', 128),
            'input_fingerprint' => self::hex($data, 'input_fingerprint'),
            'estimate_minor' => self::whole($data, 'estimate_minor'),
            'cap_minor' => self::whole($data, 'cap_minor'),
            'markup_bps' => self::whole($data, 'markup_bps'),
            'created_at' => self::date($data, 'created_at'),
            'expires_at' => self::date($data, 'expires_at'),
        ];
        if ($q['estimate_minor'] > $q['cap_minor']) throw new DomainException('ai_shadow_estimate_above_cap');
        if ($q['markup_bps'] > CoreAiSettlementV2Math::MAX_MARKUP_BPS) throw new InvalidArgumentException('ai_shadow_invalid_markup');
        if ($q['expires_at'] <= $q['created_at']) throw new InvalidArgumentException('ai_shadow_invalid_expiry');
        $q['quote_fingerprint'] = self::fingerprint($q);
        return $q;
    }

    /** Internal-only immutable quote registry. The result is not authorization to execute. */
    public function recordQuote(array $input): array
    {
        $q = self::normalizeQuote($input);
        return $this->tx(function () use ($q): array {
            $inserted = $this->insert(
                'INSERT INTO ai_settlement_v2_shadow_quotes (request_key,application_code,subject_public_id,service_code,route_key,provider_account_ref_hash,policy_version,input_fingerprint,estimate_minor,cap_minor,markup_bps,created_at,expires_at,quote_fingerprint) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                array_values($q)
            );
            $stored = $this->one('SELECT quote_fingerprint FROM ai_settlement_v2_shadow_quotes WHERE request_key=? FOR UPDATE', [$q['request_key']]);
            if (!$stored || !hash_equals((string)$stored['quote_fingerprint'], $q['quote_fingerprint'])) {
                throw new DomainException('ai_shadow_quote_conflict');
            }
            return [
                'mode'=>'shadow', 'wallet_effect'=>'none', 'idempotent'=>!$inserted,
                'request_key'=>$q['request_key'], 'quote_fingerprint'=>$q['quote_fingerprint'],
                'estimate_minor'=>(string)$q['estimate_minor'], 'cap_minor'=>(string)$q['cap_minor'],
            ];
        });
    }

    /**
     * Store only a verified final IRT receipt supplied by a trusted server adapter.
     * No inference execution, provider verification or customer debit here. A
     * receipt above cap is retained as evidence, never charged. Reversals and
     * dispatch authorization are outside this first additive shadow version.
     */
    public function recordSettledReceipt(array $input): array
    {
        $r = [
            'request_key' => self::hex($input, 'request_key', 32),
            'application_code' => self::app($input),
            'subject_public_id' => self::code($input, 'subject_public_id'),
            'quote_fingerprint' => self::hex($input, 'quote_fingerprint'),
            'provider_account_ref_hash' => self::hex($input, 'provider_account_ref_hash'),
            'provider_receipt_ref_hash' => self::hex($input, 'provider_receipt_ref_hash'),
            'evidence_hash' => self::hex($input, 'evidence_hash'),
            'evidence_source' => $input['evidence_source'] ?? null,
            'provider_settled_at' => self::date($input, 'provider_settled_at'),
        ];
        if ($r['evidence_source'] !== 'settled' || !is_string($input['provider_cost_irt'] ?? null)) {
            throw new InvalidArgumentException('ai_shadow_receipt_unverified');
        }
        $micros = CoreAiSettlementV2Math::irtMicros($input['provider_cost_irt']);
        $r['provider_cost_irt'] = intdiv($micros, CoreAiSettlementV2Math::IRT_PRECISION) . '.' . str_pad((string)($micros % CoreAiSettlementV2Math::IRT_PRECISION), 6, '0', STR_PAD_LEFT);
        $observed = self::date($input, 'observed_at');
        if ($observed < $r['provider_settled_at']) throw new InvalidArgumentException('ai_shadow_observation_precedes_settlement');
        $receiptFingerprint = self::fingerprint($r);

        return $this->tx(function () use ($r, $observed, $receiptFingerprint): array {
            $q = $this->one('SELECT application_code,subject_public_id,provider_account_ref_hash,quote_fingerprint,markup_bps,cap_minor,created_at FROM ai_settlement_v2_shadow_quotes WHERE request_key=? FOR UPDATE', [$r['request_key']]);
            if (!$q || $q['application_code'] !== $r['application_code'] || $q['subject_public_id'] !== $r['subject_public_id']
                || !hash_equals((string)$q['provider_account_ref_hash'], $r['provider_account_ref_hash'])
                || !hash_equals((string)$q['quote_fingerprint'], $r['quote_fingerprint'])) {
                throw new DomainException('ai_shadow_quote_conflict');
            }
            if ($r['provider_settled_at'] < (string)$q['created_at']) throw new DomainException('ai_shadow_settlement_precedes_quote');
            $projected = CoreAiSettlementV2Math::priceMinor($r['provider_cost_irt'], (int)$q['markup_bps']);
            $cap = CoreAiSettlementV2Math::assertMinor((int)$q['cap_minor']);
            $decision = $projected <= $cap ? 'within_cap' : 'over_cap';
            $inserted = $this->insert(
                'INSERT INTO ai_settlement_v2_shadow_receipts (request_key,provider_account_ref_hash,provider_receipt_ref_hash,receipt_fingerprint,evidence_hash,evidence_source,provider_cost_irt,projected_charge_minor,cap_decision,provider_settled_at,observed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [$r['request_key'],$r['provider_account_ref_hash'],$r['provider_receipt_ref_hash'],$receiptFingerprint,$r['evidence_hash'],$r['evidence_source'],$r['provider_cost_irt'],$projected,$decision,$r['provider_settled_at'],$observed]
            );
            $stored = $this->one('SELECT receipt_fingerprint FROM ai_settlement_v2_shadow_receipts WHERE request_key=? FOR UPDATE', [$r['request_key']]);
            if (!$stored || !hash_equals((string)$stored['receipt_fingerprint'], $receiptFingerprint)) {
                throw new DomainException('ai_shadow_receipt_conflict');
            }
            return [
                'mode'=>'shadow', 'wallet_effect'=>'none', 'idempotent'=>!$inserted,
                'request_key'=>$r['request_key'], 'projected_charge_minor'=>(string)$projected,
                'cap_decision'=>$decision, 'receipt_fingerprint'=>$receiptFingerprint,
            ];
        });
    }
}
