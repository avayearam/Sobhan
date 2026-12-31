#!/usr/bin/env python3
"""Independent exact-decimal / reserve-capture reference checks.
Not a PHP syntax or MySQL integration test. Never connects to a DB.
"""
from decimal import Decimal, ROUND_HALF_UP, getcontext
from random import Random
from pathlib import Path
import re
getcontext().prec = 50
R = Random(20261231)
INT64 = 2**63 - 1
DEN = 10_000 * 1_000_000
UNIT = 1_000
root = Path(__file__).resolve().parents[1]

def candidate_price(micros, markup):
    q, rem = divmod(micros, DEN)
    f = 10_000 + markup
    return q * f + (rem * f + DEN // 2) // DEN

def reference_price(micros, markup):
    return int((Decimal(micros) / Decimal(1_000_000) * (Decimal(10_000 + markup) / Decimal(10_000))).quantize(Decimal(1), rounding=ROUND_HALF_UP))

def ceilwhole(x):
    q, rem = divmod(x, UNIT)
    return q + bool(rem)

assert candidate_price(3_200_000_000, 2_000) == 3840
for _ in range(50_000):
    micros, markup = R.randrange(INT64+1), R.randrange(100_001)
    assert candidate_price(micros, markup) == reference_price(micros, markup)
print('PASS: 50,000 independent Decimal rounding comparisons')
for _ in range(50_000):
    cap = R.randrange((INT64 // UNIT) * UNIT + 1)
    carry = R.randrange(UNIT)
    actual = R.randrange(cap + 1)
    carry_reserve = min(cap, carry)
    whole_reserve = ceilwhole(cap - carry_reserve)
    carry_used = min(actual, carry_reserve)
    whole_debit = ceilwhole(actual - carry_used)
    rem = (actual - carry_used) % UNIT
    created = UNIT-rem if rem else 0
    released = carry_reserve - carry_used
    assert whole_debit <= whole_reserve and released >= 0
    assert whole_debit * UNIT + carry_used - created == actual
    assert 0 <= created < UNIT
print('PASS: 50,000 reserve/capture amount-conservation reference cases')

schema = (root/'migrations/2026-12-31-ai-settlement-v2-shadow.sql').read_text()
schema = re.sub(r'^--.*$', '', schema, flags=re.M)
statements = [x.strip() for x in schema.split(';') if x.strip()]
names = re.findall(r'CREATE TABLE IF NOT EXISTS\s+(\w+)', schema, re.I)
assert len(statements) == 2 and names == ['ai_settlement_v2_shadow_quotes','ai_settlement_v2_shadow_receipts']
assert all(x.upper().startswith('CREATE TABLE IF NOT EXISTS AI_SETTLEMENT_V2_SHADOW_') for x in statements)
assert not re.search(r'\b(wallets|wallet_transactions|wallet_entries|usage_events|credit_assets|orders|payments|subscriptions)\b', schema, re.I)
print('PASS: static migration check: only two isolated CREATE TABLE statements, no legacy schema/data changes')
store = (root/'runtime/src/CoreAiSettlementV2ShadowStore.php').read_text()
refs = re.findall(r'\b(?:INSERT INTO|UPDATE|DELETE FROM|FROM|JOIN)\s+([a-z_][a-z0-9_]*)', store, re.I)
# Filter prose in comments; SQL literal statements must target shadow tables.
statements = re.findall(r"'(?:INSERT INTO|SELECT .*? FROM)\s+[^'\n]+'", store, re.I)
assert len(statements) == 5, statements
for s in statements:
    assert 'ai_settlement_v2_shadow_' in s
    assert not re.search(r'\b(wallets|wallet_transactions|wallet_entries|usage_events|credit_assets|orders|payments|subscriptions)\b', s, re.I)
print('PASS: static source check: shadow store SQL uses only the two new tables')
print('LIMITATION: This is not a PHP runtime, syntax, or MariaDB integration test.')
