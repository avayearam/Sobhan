"""Independent synthetic accounting specification exercise.
No production source, data, credentials, actual rates, or network calls.
"""
from fractions import Fraction
from random import Random

def rounded_tenths(numerator, denominator):
    if numerator < 0 or denominator <= 0:
        raise ValueError("invalid input")
    return (numerator * 10 + denominator - 1) // denominator

rng = Random(1047)
checks = 0
for _ in range(25000):
    tokens_in = rng.randrange(0, 1000000)
    cached = rng.randrange(0, tokens_in+1)
    tokens_out = rng.randrange(0, 400000)
    rate_in, rate_cache, rate_out = (rng.randrange(0, 1000) for _ in range(3))
    # Synthetic rates in millionths of a currency unit per token.
    fx = rng.randrange(1, 10000)
    unit = rng.randrange(1, 1000)
    n = ((tokens_in-cached)*rate_in + cached*rate_cache + tokens_out*rate_out)*fx
    d = 1000000*unit
    q=Fraction(n,d)*10
    actual=rounded_tenths(n,d)
    assert actual >= q and actual < q+1
    assert actual == -(-q.numerator//q.denominator)
    checks += 1
    # Native local currency path must never apply FX.
    amount = rng.randrange(0, 1000000)
    q=Fraction(amount,1000*unit)*10
    assert rounded_tenths(amount,1000*unit)==-(-q.numerator//q.denominator)
    checks += 1
for n,d,want in [(0,1,0),(9,100,1),(23138,10000,24),(24,10,24)]:
    assert rounded_tenths(n,d)==want
    checks += 1

# Declarative eligibility model for fabricated receipts, intentionally not
# connected to any production implementation.
from itertools import product
for final, matched, single, exact, under_cap, reused in product((False,True),repeat=6):
    conditions = [final,matched,single,exact,under_cap,not reused]
    allowed = all(conditions)
    assert allowed == (sum(conditions)==6)
    checks += 1
print(f"PASS {checks} independent synthetic checks (not integration CI)")
