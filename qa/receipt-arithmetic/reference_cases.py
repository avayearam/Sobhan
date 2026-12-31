# Standalone generated test vectors; no production data, endpoints, or secrets.
from decimal import Decimal, ROUND_HALF_UP, getcontext
import json, random
getcontext().prec=60
rng=random.Random(20261231)
for i in range(25000):
    n=rng.randrange(0,10000000); scale=rng.randrange(3,13); usd=Decimal(n).scaleb(-scale)
    fx=Decimal(rng.randrange(1,1000000)).scaleb(-rng.randrange(0,7)); markup=rng.randrange(0,100001); cap=rng.randrange(0,10000000)
    if i==0: usd=Decimal('0.000004999999'); fx=Decimal('100000'); markup=0; cap=300
    native=format(usd,'E') if i%2 else format(usd,'f')
    rate=format(fx,'f'); irt=usd*fx; factor=Decimal(1)+Decimal(markup)/10000
    charge=int((irt*factor).quantize(Decimal(1),rounding=ROUND_HALF_UP)); stored=irt.quantize(Decimal('0.000001'),rounding=ROUND_HALF_UP)
    derived=int((stored*factor).quantize(Decimal(1),rounding=ROUND_HALF_UP)); err=None
    if derived!=charge: err='ai_receipt_precision_boundary_requires_review'; charge=None
    print(json.dumps({'native':native,'rate':rate,'markup':markup,'cap':cap,'charge':charge,'decision':None if charge is None else 'within_cap' if charge<=cap else 'over_cap','error':err},separators=(',',':')))
