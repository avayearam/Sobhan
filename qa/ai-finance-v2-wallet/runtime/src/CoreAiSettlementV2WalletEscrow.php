<?php
declare(strict_types=1);

require_once __DIR__ . '/CoreAiSettlementV2Math.php';
require_once __DIR__ . '/CoreAiSettlementV2ShadowStore.php';
require_once __DIR__ . '/CoreAiSettlementV2WalletProjection.php';

/**
 * Phase 2A wallet integration, explicitly restricted to a local disposable
 * fixture database. This is NOT a production entry point or receipt verifier.
 * Pre-fund a separate exact-minor escrow with posted whole-MAGIC movements.
 * No change to existing whole units, usage_events, or reserved_balance.
 */
final class CoreAiSettlementV2WalletEscrow
{
    private const UNIT = 1000;
    private string $fixtureDatabase;

    public function __construct(private PDO $db)
    {
        if (PHP_INT_SIZE !== 8 || $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || getenv('MAGIC_AI_V2_WALLET_TEST_ALLOW') !== 'YES'
            || $db->inTransaction()) throw new DomainException('ai_v2_wallet_sandbox_only');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->fixtureDatabase = (string)$db->query('SELECT DATABASE()')->fetchColumn();
        $this->assertSandbox();
        // Transactional fixture only: fail before writes if any required table is non-InnoDB.
        $required=['subjects','applications','products','credit_assets','wallets','wallet_transactions','wallet_entries','usage_events','payments','orders','ai_settlement_v2_shadow_quotes','ai_settlement_v2_shadow_receipts','ai_settlement_v2_wallet_accounts','ai_settlement_v2_wallet_holds','ai_settlement_v2_wallet_journal'];
        $st=$db->prepare('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=?');
        $st->execute([$this->fixtureDatabase]);
        $engines=$st->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($required as $table) {
            if (($engines[$table]??null)!=='InnoDB') throw new DomainException('ai_v2_wallet_fixture_engine_mismatch');
        }
    }

    private function assertSandbox(): void
    {
        $connection = (string)$this->db->getAttribute(PDO::ATTR_CONNECTION_STATUS);
        if (getenv('MAGIC_AI_V2_WALLET_TEST_ALLOW') !== 'YES'
            || !preg_match('/\A(?:127\.0\.0\.1|localhost)(?:\s|$)/D', $connection)
            || !preg_match('/\Amagic_ai_v2_test_[A-Za-z0-9_]+\z/D', $this->fixtureDatabase)
            || (string)$this->db->query('SELECT DATABASE()')->fetchColumn() !== $this->fixtureDatabase) {
            throw new DomainException('ai_v2_wallet_sandbox_only');
        }
    }

    private function tx(callable $fn): array
    {
        if ($this->db->inTransaction()) throw new LogicException('ai_v2_wallet_nested_transaction');
        $this->assertSandbox();
        for ($attempt=0; ; $attempt++) {
            // Every projection is read after the shared wallet lock on this
            // same connection. Never hold a repeatable-read snapshot from before it.
            $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $this->db->beginTransaction();
            $committing = false;
            try {
                $out = $fn();
                $committing = true;
                $this->db->commit();
                return $out;
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
                // A failed/ambiguous commit is never automatically retried here.
                // Caller may safely resubmit the same bound request key.
                if (!$committing && $attempt < 2 && $e instanceof PDOException
                    && in_array((int)($e->errorInfo[1] ?? 0), [1205,1213], true)) {
                    usleep(10000 * ($attempt + 1));
                    continue;
                }
                throw $e;
            }
        }
    }

    private function one(string $sql, array $params = []): ?array
    {
        $st = $this->db->prepare($sql); $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        if ($st->fetch(PDO::FETCH_ASSOC) !== false) throw new DomainException('ai_v2_wallet_ambiguous_row');
        return $row;
    }

    private function exec(string $sql, array $params = []): void
    {
        $st = $this->db->prepare($sql); $st->execute($params);
    }

    private static function number(mixed $v): int
    {
        if (is_int($v) && $v >= 0) return $v;
        if (!is_string($v) || !preg_match('/\A(?:0|[1-9][0-9]*)\z/D',$v)
            || strlen($v) > strlen((string)PHP_INT_MAX)
            || (strlen($v) === strlen((string)PHP_INT_MAX) && strcmp($v,(string)PHP_INT_MAX)>0)) {
            throw new DomainException('ai_v2_wallet_integer_invalid');
        }
        return (int)$v;
    }

    private static function plus(int $a, int $b): int
    {
        if ($a < 0 || $b < 0 || $a > PHP_INT_MAX - $b) throw new OverflowException('ai_v2_wallet_arithmetic_overflow');
        return $a + $b;
    }

    private static function wholeMinor(int $whole): int
    {
        if ($whole < 0 || $whole > intdiv(PHP_INT_MAX, self::UNIT)) throw new OverflowException('ai_v2_wallet_arithmetic_overflow');
        return $whole * self::UNIT;
    }

    private static function inputs(string $request, string $owner): void
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/D',$request) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D',$owner)) {
            throw new InvalidArgumentException('ai_v2_wallet_invalid_request');
        }
    }

    private function scope(string $owner): array
    {
        // Lock order: canonical subject -> exact MAGIC wallet -> quote -> account -> hold -> receipt.
        // Reject aliases/merged owners; a later pilot needs merge/reconcile integration.
        $subject = $this->one('SELECT id,public_id,status,merged_into_subject_id FROM subjects WHERE public_id=? FOR UPDATE',[$owner]);
        if (!$subject || $subject['public_id'] !== $owner || $subject['status'] !== 'active' || $subject['merged_into_subject_id'] !== null) {
            throw new DomainException('ai_v2_wallet_owner_not_canonical');
        }
        $app=$this->one("SELECT id FROM applications WHERE code='magic_ai' AND status='active'");
        $product=$this->one("SELECT id FROM products WHERE code='magic_ai' AND status='active'");
        $asset=$this->one("SELECT id FROM credit_assets WHERE code='MAGIC' AND status='active'");
        if (!$app || !$product || !$asset) throw new DomainException('ai_v2_wallet_scope_missing');
        $sid=self::number($subject['id']); $assetId=self::number($asset['id']);
        $wallet=$this->one('SELECT id,subject_id,asset_id,balance,reserved_balance,lifetime_credit,lifetime_debit,status FROM wallets WHERE subject_id=? AND asset_id=? FOR UPDATE',[$sid,$assetId]);
        if (!$wallet || $wallet['status']!=='active') throw new DomainException('ai_v2_wallet_not_active');
        foreach (['id','subject_id','asset_id','balance','reserved_balance','lifetime_credit','lifetime_debit'] as $k) $wallet[$k]=self::number($wallet[$k]);
        if ($wallet['reserved_balance'] > $wallet['balance']) throw new DomainException('ai_v2_wallet_legacy_reservation_inconsistent');
        return ['wallet'=>$wallet,'subject_id'=>$sid,'product_id'=>self::number($product['id']),'app_id'=>self::number($app['id'])];
    }

    private function quote(string $request, string $owner): array
    {
        $q=$this->one('SELECT * FROM ai_settlement_v2_shadow_quotes WHERE request_key=? FOR UPDATE',[$request]);
        if (!$q || $q['subject_public_id'] !== $owner || $q['application_code'] !== 'magic_ai') throw new DomainException('ai_v2_wallet_quote_owner_conflict');
        foreach (['estimate_minor','cap_minor','markup_bps'] as $key) $q[$key]=self::number($q[$key]);
        $recomputed=CoreAiSettlementV2ShadowStore::normalizeQuote($q);
        if (!hash_equals($recomputed['quote_fingerprint'], (string)$q['quote_fingerprint'])) throw new DomainException('ai_v2_wallet_quote_fingerprint_conflict');
        return $q;
    }

    private function account(array $s, bool $create): array
    {
        $wid=$s['wallet']['id'];
        $a=$this->one('SELECT * FROM ai_settlement_v2_wallet_accounts WHERE wallet_id=? FOR UPDATE',[$wid]);
        if (!$a && $create) {
            $this->exec('INSERT INTO ai_settlement_v2_wallet_accounts (wallet_id,subject_id,product_id,liquid_minor,held_minor) VALUES (?,?,?,0,0)',[$wid,$s['subject_id'],$s['product_id']]);
            $a=$this->one('SELECT * FROM ai_settlement_v2_wallet_accounts WHERE wallet_id=? FOR UPDATE',[$wid]);
        }
        if (!$a || self::number($a['subject_id'])!==$s['subject_id'] || self::number($a['product_id'])!==$s['product_id']) throw new DomainException('ai_v2_wallet_account_scope_conflict');
        $a['liquid_minor']=self::number($a['liquid_minor']); $a['held_minor']=self::number($a['held_minor']);
        if ($a['liquid_minor'] >= self::UNIT) throw new DomainException('ai_v2_wallet_liquid_not_normalized');
        $this->assertHeld($wid,$a['held_minor']);
        $j=$this->one('SELECT COALESCE(SUM(j.delta_liquid_minor),0) liquid,COALESCE(SUM(j.delta_held_minor),0) held,COALESCE(SUM(CAST(j.delta_wallet_whole AS DECIMAL(30,0))*1000+j.delta_liquid_minor+j.delta_held_minor+j.delta_spent_minor),0) net FROM ai_settlement_v2_wallet_journal j JOIN ai_settlement_v2_wallet_holds h ON h.request_key=j.request_key WHERE h.wallet_id=?',[$wid]);
        if (!$j || self::number($j['liquid'])!==$a['liquid_minor'] || self::number($j['held'])!==$a['held_minor'] || self::number($j['net'])!==0) throw new DomainException('ai_v2_wallet_journal_aggregate_mismatch');
        return $a;
    }

    private function assertHeld(int $wallet, int $expected): void
    {
        $row=$this->one("SELECT COALESCE(SUM(CAST(funded_whole AS DECIMAL(30,0))*1000+carry_used_minor),0) held FROM ai_settlement_v2_wallet_holds WHERE wallet_id=? AND status='reserved'",[$wallet]);
        if (!$row || self::number($row['held']) !== $expected) throw new DomainException('ai_v2_wallet_hold_aggregate_mismatch');
    }

    private function hold(string $request,array $s,array $q): ?array
    {
        $h=$this->one('SELECT * FROM ai_settlement_v2_wallet_holds WHERE request_key=? FOR UPDATE',[$request]);
        if (!$h) return null;
        if (self::number($h['wallet_id'])!==$s['wallet']['id'] || !hash_equals((string)$q['quote_fingerprint'],(string)$h['quote_fingerprint']) || self::number($h['cap_minor'])!==$q['cap_minor']) throw new DomainException('ai_v2_wallet_hold_conflict');
        $used=self::number($h['carry_used_minor']); $funded=self::number($h['funded_whole']);
        $expected=CoreAiSettlementV2Math::reserve($q['cap_minor'],$used);
        if ($expected['carry_reserved_minor']!==$used || $expected['whole_magic_reserved']!==$funded) throw new DomainException('ai_v2_wallet_hold_funding_mismatch');
        return $h;
    }

    /** Post a whole-unit delta to the canonical legacy ledger, atomically with the new journal. */
    private function post(array $s,string $request,int $whole,string $kind): ?int
    {
        if ($whole===0) return null;
        $w=$s['wallet']; $credit=$kind==='return';
        $direction=$credit?'credit':'debit'; $type=$credit?'refund':'service_usage';
        $table=$credit?'ai_v2_escrow_return':'ai_v2_escrow_funding';
        $ref=$credit?'ai_usage_refund':'ai_usage';
        if (!$credit && $whole > $w['balance']-$w['reserved_balance']) throw new DomainException('ai_v2_wallet_insufficient_physical');
        $after=$credit?self::plus($w['balance'],$whole):$w['balance']-$whole;
        $lifetime=$credit?'lifetime_credit':'lifetime_debit';
        $next=self::plus($w[$lifetime],$whole);
        $this->exec("UPDATE wallets SET balance=?, $lifetime=? WHERE id=?",[$after,$next,$w['id']]);
        $meta=json_encode(['version'=>'ai-v2-escrow','request_key'=>$request,'whole_magic'=>$whole,'kind'=>$kind],JSON_THROW_ON_ERROR);
        $this->exec('INSERT INTO wallet_transactions (public_id,wallet_id,transaction_type,status,amount,direction,source_application_id,source_table,source_key,idempotency_key,reference_type,reference_id,description,metadata_json,occurred_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(3))', [strtoupper(substr(bin2hex(random_bytes(16)),0,26)),$w['id'],$type,'posted',$whole,$direction,$s['app_id'],$table,$request,'ai-v2:'.$request.':'.$kind,$ref,$request,'AI V2 escrow '.$kind,$meta]);
        $id=self::number($this->db->lastInsertId());
        if ($id===0) throw new DomainException('ai_v2_wallet_ledger_id_missing');
        $this->exec('INSERT INTO wallet_entries (transaction_id,wallet_id,asset_id,direction,amount,signed_amount,balance_after) VALUES (?,?,?,?,?,?,?)',[$id,$w['id'],$w['asset_id'],$direction,$whole,$credit?$whole:-$whole,$after]);
        return $id;
    }

    private function journal(string $request,string $transition,int $walletDelta,int $liquidDelta,int $heldDelta,int $spentDelta,?int $tx): void
    {
        // Test the conservation identity using integer-only grouped deltas.
        $funded=self::wholeMinor(abs($walletDelta));
        if ($transition==='reserve') {
            if ($walletDelta>0 || $liquidDelta>0 || $heldDelta<0 || $spentDelta!==0 || self::plus($funded,-$liquidDelta)!==$heldDelta) throw new LogicException('ai_v2_wallet_journal_not_balanced');
        } else {
            if ($walletDelta<0 || $heldDelta>0 || $spentDelta<0) throw new LogicException('ai_v2_wallet_journal_not_balanced');
            $lhs=self::plus($funded,$spentDelta);
            if ($liquidDelta>=0) $lhs=self::plus($lhs,$liquidDelta); else $lhs+=$liquidDelta;
            if ($lhs!==-$heldDelta) throw new LogicException('ai_v2_wallet_journal_not_balanced');
        }
        if (($walletDelta===0)!==($tx===null)) throw new LogicException('ai_v2_wallet_journal_tx_mismatch');
        $this->exec('INSERT INTO ai_settlement_v2_wallet_journal (request_key,transition,delta_wallet_whole,delta_liquid_minor,delta_held_minor,delta_spent_minor,ledger_tx_id,created_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(3))',[$request,$transition,$walletDelta,$liquidDelta,$heldDelta,$spentDelta,$tx]);
    }

    private function output(array $h,array $a,bool $idem): array
    {
        $out=['request_key'=>(string)$h['request_key'],'status'=>(string)$h['status'],'wallet_id'=>self::number($h['wallet_id']),'cap_minor'=>self::number($h['cap_minor']),'funded_whole'=>self::number($h['funded_whole']),'liquid_minor'=>self::number($a['liquid_minor']),'held_minor'=>self::number($a['held_minor']),'idempotent'=>$idem,'mode'=>'sandbox_escrow'];
        foreach (['actual_minor','returned_whole','funding_tx_id','return_tx_id'] as $k) $out[$k]=$h[$k]===null?null:self::number($h[$k]);
        return $out;
    }

    public function reserve(string $requestKey,string $subjectPublicId): array
    {
        self::inputs($requestKey,$subjectPublicId);
        return $this->tx(function() use ($requestKey,$subjectPublicId): array {
            $s=$this->scope($subjectPublicId); $q=$this->quote($requestKey,$subjectPublicId);
            $a=$this->account($s,true); $h=$this->hold($requestKey,$s,$q);
            if ($h) return $this->output($h,$a,true);
            // Expiration only applies to new dispatch authorization; pending settlement may finish later.
            $clock=$this->one('SELECT UTC_TIMESTAMP(3) now_utc');
            if (strcmp((string)$q['created_at'],(string)$clock['now_utc'])>0 || strcmp((string)$q['expires_at'],(string)$clock['now_utc'])<=0) throw new DomainException('ai_v2_wallet_quote_expired_or_future');
            if ($this->one('SELECT request_key FROM ai_settlement_v2_shadow_receipts WHERE request_key=? FOR UPDATE',[$requestKey])) throw new DomainException('ai_v2_wallet_receipt_precedes_reservation');
            $view=CoreAiSettlementV2WalletProjection::available($this->db,$s['wallet'],$s['subject_id'],$s['product_id']);
            $plan=CoreAiSettlementV2Math::reserve($q['cap_minor'],$a['liquid_minor']);
            $carry=$plan['carry_reserved_minor']; $whole=$plan['whole_magic_reserved'];
            if ($whole > min($view['physical_available'],$view['product_available'])) throw new DomainException('ai_v2_wallet_insufficient_scoped');
            $held=self::plus(self::wholeMinor($whole),$carry);
            $newHeld=self::plus($a['held_minor'],$held); $newLiquid=$a['liquid_minor']-$carry;
            $id=$this->post($s,$requestKey,$whole,'fund');
            $this->exec("INSERT INTO ai_settlement_v2_wallet_holds (request_key,wallet_id,quote_fingerprint,cap_minor,funded_whole,carry_used_minor,status,funding_tx_id,reserved_at) VALUES (?,?,?,?,?,?,'reserved',?,UTC_TIMESTAMP(3))",[$requestKey,$s['wallet']['id'],$q['quote_fingerprint'],$q['cap_minor'],$whole,$carry,$id]);
            $this->exec('UPDATE ai_settlement_v2_wallet_accounts SET liquid_minor=?,held_minor=? WHERE wallet_id=?',[$newLiquid,$newHeld,$s['wallet']['id']]);
            $this->journal($requestKey,'reserve',-$whole,-$carry,$held,0,$id);
            $a=$this->account($s,false); $h=$this->hold($requestKey,$s,$q);
            if (!$h) throw new LogicException('ai_v2_wallet_hold_missing');
            return $this->output($h,$a,false);
        });
    }

    public function capture(string $requestKey,string $subjectPublicId,string $verifiedEvidenceHash): array
    {
        self::inputs($requestKey,$subjectPublicId);
        if (!preg_match('/\A[a-f0-9]{64}\z/D',$verifiedEvidenceHash)) throw new InvalidArgumentException('ai_v2_wallet_invalid_evidence');
        return $this->finish($requestKey,$subjectPublicId,$verifiedEvidenceHash);
    }

    public function release(string $requestKey,string $subjectPublicId): array
    {
        self::inputs($requestKey,$subjectPublicId);
        return $this->finish($requestKey,$subjectPublicId,null);
    }

    private function finish(string $requestKey,string $subjectPublicId,?string $evidence): array
    {
        return $this->tx(function() use ($requestKey,$subjectPublicId,$evidence): array {
            $s=$this->scope($subjectPublicId); $q=$this->quote($requestKey,$subjectPublicId);
            $a=$this->account($s,false); $h=$this->hold($requestKey,$s,$q);
            if (!$h) throw new DomainException('ai_v2_wallet_hold_missing');
            $r=$this->one('SELECT * FROM ai_settlement_v2_shadow_receipts WHERE request_key=? FOR UPDATE',[$requestKey]);
            $actual=0; $receiptFingerprint=null; $status=$evidence===null?'released':'captured'; $transition=$evidence===null?'release':'capture';
            if ($evidence!==null) {
                // The input is trusted fixture evidence only. A matching hash is not provider verification.
                if (!$r || $r['evidence_source']!=='settled' || !hash_equals((string)$r['evidence_hash'],$evidence)
                    || !hash_equals((string)$r['provider_account_ref_hash'],(string)$q['provider_account_ref_hash'])) throw new DomainException('ai_v2_wallet_receipt_unverified');
                if (strcmp((string)$r['provider_settled_at'],(string)$h['reserved_at'])<0 || strcmp((string)$r['observed_at'],(string)$r['provider_settled_at'])<0) throw new DomainException('ai_v2_wallet_receipt_precedes_funding');
                $actual=CoreAiSettlementV2Math::settledPriceMinor('settled',(string)$r['provider_cost_irt'],$q['markup_bps'],$q['cap_minor']);
                if ($r['cap_decision']!=='within_cap' || self::number($r['projected_charge_minor'])!==$actual) throw new DomainException('ai_v2_wallet_receipt_not_reconciled');
                $receiptFingerprint=(string)$r['receipt_fingerprint'];
            }
            if ($h['status']!=='reserved') {
                if ($h['status']!==$status || self::number($h['actual_minor'])!==$actual || $h['receipt_fingerprint']!==$receiptFingerprint) throw new DomainException('ai_v2_wallet_terminal_conflict');
                return $this->output($h,$a,true);
            }
            if ($evidence===null && $r) {
                $projected=CoreAiSettlementV2Math::priceMinor((string)$r['provider_cost_irt'],$q['markup_bps']);
                if ($r['evidence_source']!=='settled' || !hash_equals((string)$r['provider_account_ref_hash'],(string)$q['provider_account_ref_hash']) || self::number($r['projected_charge_minor'])!==$projected) throw new DomainException('ai_v2_wallet_receipt_not_reconciled');
                if ($r['cap_decision']!=='over_cap' || $projected<=$q['cap_minor']) throw new DomainException('ai_v2_wallet_settled_receipt_exists');
            }
            // Fail closed on a ledger/scope mismatch before releasing any prefunded value.
            CoreAiSettlementV2WalletProjection::available($this->db,$s['wallet'],$s['subject_id'],$s['product_id']);
            $held=self::plus(self::wholeMinor(self::number($h['funded_whole'])),self::number($h['carry_used_minor']));
            if ($actual>$held || $held>$a['held_minor']) throw new DomainException('ai_v2_wallet_hold_aggregate_mismatch');
            $liquid=self::plus($a['liquid_minor'],$held-$actual);
            $returned=intdiv($liquid,self::UNIT); $newLiquid=$liquid%self::UNIT; $newHeld=$a['held_minor']-$held;
            $id=$this->post($s,$requestKey,$returned,'return');
            $this->exec('UPDATE ai_settlement_v2_wallet_holds SET status=?,actual_minor=?,receipt_fingerprint=?,returned_whole=?,return_tx_id=?,finished_at=UTC_TIMESTAMP(3) WHERE request_key=?',[$status,$actual,$receiptFingerprint,$returned,$id,$requestKey]);
            $this->exec('UPDATE ai_settlement_v2_wallet_accounts SET liquid_minor=?,held_minor=? WHERE wallet_id=?',[$newLiquid,$newHeld,$s['wallet']['id']]);
            $this->journal($requestKey,$transition,$returned,$newLiquid-$a['liquid_minor'],-$held,$actual,$id);
            $a=$this->account($s,false); $h=$this->hold($requestKey,$s,$q);
            if (!$h) throw new LogicException('ai_v2_wallet_hold_missing');
            return $this->output($h,$a,false);
        });
    }
}
