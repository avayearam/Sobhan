<?php
declare(strict_types=1);
require_once __DIR__.'/../ai-finance-v2-wallet/runtime/src/CoreAiSettlementV2Math.php';
require_once __DIR__.'/ExactJson.php';

/** Exact decimal USD -> IRT conversion; never accepts a PHP float. */
final class QaNativeMoney
{
    // Canonical nonnegative amount, at most 18 significant/12 fractional digits.
    public static function usd(mixed $v):string{
        if(!$v instanceof QaJsonNumber)throw new DomainException('ai_receipt_native_cost_missing');
        return self::decimal($v->lexeme,12);
    }
    public static function fx(string $s):string{
        $v=self::decimal($s,6);if($v==='0')throw new DomainException('ai_receipt_fx_invalid');return $v;
    }
    public static function decimal(string $s,int $maxFraction):string{
        if(!preg_match('/\A(0|[1-9][0-9]{0,17})(?:\.([0-9]{1,24}))?(?:[eE]([+-]?[0-9]{1,2}))?\z/D',$s,$m))throw new DomainException('ai_receipt_decimal_invalid');
        $whole=$m[1];$frac=$m[2]??'';$e=(int)($m[3]??0);if(abs($e)>24)throw new DomainException('ai_receipt_decimal_invalid');
        $digits=$whole.$frac;$point=strlen($whole)+$e;
        if($point<0){$digits=str_repeat('0',-$point).$digits;$point=0;}if($point>strlen($digits))$digits=str_pad($digits,$point,'0');
        $a=ltrim(substr($digits,0,$point),'0');$b=rtrim(substr($digits,$point),'0');$a=$a===''?'0':$a;
        if(strlen($a)>18||strlen($b)>$maxFraction||strlen(ltrim($a.$b,'0'))>24)throw new DomainException('ai_receipt_decimal_precision');
        return $a.($b===''?'':'.'.$b);
    }
    private static function integerProduct(string $a,string $b):string{
        $a=strrev($a);$b=strrev($b);$r=array_fill(0,strlen($a)+strlen($b)+1,0);
        for($i=0;$i<strlen($a);$i++)for($j=0;$j<strlen($b);$j++)$r[$i+$j]+=(int)$a[$i]*(int)$b[$j];
        for($i=0;$i<count($r)-1;$i++){$r[$i+1]+=intdiv($r[$i],10);$r[$i]%=10;}
        $v=ltrim(implode('',array_reverse($r)),'0');return $v===''?'0':$v;
    }
    /** Round nonnegative decimal integer digits once, half up at scale. */
    private static function roundWhole(string $digits,int $scale):string{
        if($scale<=0)return ltrim($digits.str_repeat('0',-$scale),'0')?:'0';
        $p=str_pad($digits,$scale+1,'0',STR_PAD_LEFT);$head=substr($p,0,-$scale);$tail=substr($p,-$scale);
        if($tail[0]>='5'){$head=str_split($head);$carry=1;for($i=count($head)-1;$i>=0&&$carry;$i--){$n=(int)$head[$i]+$carry;$head[$i]=(string)($n%10);$carry=intdiv($n,10);}$head=($carry?'1':'').implode('',$head);}
        return ltrim($head,'0')?:'0';
    }
    private static function scaled(string $d,int $scale):string{$p=str_pad($d,$scale+1,'0',STR_PAD_LEFT);if($scale===0)return ltrim($p,'0')?:'0';$a=ltrim(substr($p,0,-$scale),'0')?:'0';$b=rtrim(substr($p,-$scale),'0');return $a.($b===''?'':'.'.$b);}
    private static function whole(string $value):int{$max=(string)PHP_INT_MAX;if(strlen($value)>strlen($max)||(strlen($value)===strlen($max)&&strcmp($value,$max)>0))throw new OverflowException('ai_receipt_price_overflow');return (int)$value;}
    public static function convert(string $usd,string $irtPerUsd,int $markupBps,int $cap):array{
        if($markupBps<0||$markupBps>CoreAiSettlementV2Math::MAX_MARKUP_BPS)throw new InvalidArgumentException('ai_settlement_markup_out_of_range');CoreAiSettlementV2Math::assertMinor($cap);
        $usd=self::decimal($usd,12);$rate=self::fx($irtPerUsd);$a=explode('.',$usd,2);$b=explode('.',$rate,2);$scale=strlen($a[1]??'')+strlen($b[1]??'');
        $prod=self::integerProduct(implode('',$a),implode('',$b));$exact=self::scaled($prod,$scale);
        // Price directly from native cost * FX * markup, rounded once at the
        // customer minor boundary. Retain the full exact IRT decimal in the
        // new evidence; the older shadow receipt has a six-decimal field.
        $sale=self::integerProduct($prod,(string)(10000+$markupBps));
        $charge=CoreAiSettlementV2Math::assertMinor(self::whole(self::roundWhole($sale,$scale+4)));
        $stored=self::scaled(self::roundWhole($prod,$scale-6),6);
        // Shadow's normalized micros are representational only; reject the
        // rare half-up boundary where they would change the exact charge.
        if(CoreAiSettlementV2Math::priceMinor($stored,$markupBps)!==$charge)throw new DomainException('ai_receipt_precision_boundary_requires_review');
        return ['currency'=>'USD','native_amount'=>$usd,'irt_per_usd'=>$rate,'provider_cost_irt_exact'=>$exact,'provider_cost_irt'=>$stored,'charge_minor'=>$charge,'cap_decision'=>$charge<=$cap?'within_cap':'over_cap'];
    }
}
