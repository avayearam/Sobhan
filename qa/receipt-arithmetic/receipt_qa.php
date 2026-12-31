<?php
declare(strict_types=1);
require __DIR__.'/NativeMoney.php';
function expectReject(string $s):void{try{QaExactJson::decode($s);throw new RuntimeException('accepted malformed JSON');}catch(DomainException $e){if($e->getMessage()!=='ai_receipt_json_invalid')throw $e;}}
foreach(['{"x":1,"\\u0078":2}','{"x":1,}','[1,]','01','1e','true false','{"nested":{"a":0,"a":1}}','{"x":"\\uD800"}',str_repeat('[',35).str_repeat(']',35)] as $s)expectReject($s);
if(QaNativeMoney::usd(QaExactJson::decode('1.5e-3'))!=='0.0015')throw new RuntimeException('decimal exponent case');
if(QaNativeMoney::convert('0.0015','120000',2000,300)['charge_minor']!==216)throw new RuntimeException('known result');
try{QaNativeMoney::usd(0.0015);throw new RuntimeException('float accepted');}catch(DomainException $e){if($e->getMessage()!=='ai_receipt_native_cost_missing')throw $e;}
$count=0;$accepted=0;$rejected=0;
while(($line=fgets(STDIN))!==false){$v=json_decode($line,true,32,JSON_THROW_ON_ERROR);try{$amount=QaNativeMoney::usd(QaExactJson::decode($v['native']));$r=QaNativeMoney::convert($amount,$v['rate'],$v['markup'],$v['cap']);if($v['error']!==null||$r['charge_minor']!==$v['charge']||$r['cap_decision']!==$v['decision'])throw new RuntimeException('reference mismatch: '.$count);$accepted++;}catch(DomainException $e){if($v['error']!==$e->getMessage())throw $e;$rejected++;}$count++;}
if($count!==25000||$accepted===0||$rejected===0)throw new RuntimeException('incomplete cases');echo "PASS $count independent decimal comparisons ($accepted exact; $rejected rejected precision), 12 JSON/lexeme checks\n";
