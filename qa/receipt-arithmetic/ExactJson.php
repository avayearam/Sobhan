<?php
declare(strict_types=1);

/** Internal bounded JSON reader preserving unrounded number lexemes and rejecting duplicate keys. */
final class QaJsonNumber
{
    public function __construct(public readonly string $lexeme) {}
}
final class QaExactJson
{
    private int $i=0;
    private int $n;
    private function __construct(private string $s){$this->n=strlen($s);if($this->n<1||$this->n>262144)self::fail();}
    private static function fail(): never{throw new DomainException('ai_receipt_json_invalid');}
    public static function decode(string $s): mixed{$p=new self($s);$v=$p->value(0);$p->ws();if($p->i!==$p->n)self::fail();return $v;}
    private function ws():void{while($this->i<$this->n&&str_contains(" \t\r\n",$this->s[$this->i]))$this->i++;}
    private function take(string $c):bool{$this->ws();if(($this->s[$this->i]??'')!==$c)return false;$this->i++;return true;}
    private function string():string{
        $this->ws();$start=$this->i;if(($this->s[$this->i]??'')!=='"')self::fail();$this->i++;
        while($this->i<$this->n){$c=$this->s[$this->i++];if($c==='\\'){if($this->i>=$this->n)self::fail();$this->i++;continue;}if($c==='"'){
            try{$v=json_decode(substr($this->s,$start,$this->i-$start),true,4,JSON_THROW_ON_ERROR);}catch(JsonException){self::fail();}
            if(!is_string($v))self::fail();return $v;
        }}self::fail();
    }
    private function value(int $d):mixed{
        if($d>32)self::fail();$this->ws();$c=$this->s[$this->i]??'';
        if($c==='"')return $this->string();
        if($c==='{'){$this->i++;$o=new stdClass();if($this->take('}'))return $o;do{$k=$this->string();if($k===''||str_contains($k,"\0")||property_exists($o,$k)||!$this->take(':'))self::fail();$o->{$k}=$this->value($d+1);if($this->take('}'))return $o;}while($this->take(','));self::fail();}
        if($c==='['){$this->i++;$a=[];if($this->take(']'))return $a;do{$a[]=$this->value($d+1);if($this->take(']'))return $a;}while($this->take(','));self::fail();}
        foreach(['true'=>true,'false'=>false,'null'=>null] as $k=>$v){if(substr($this->s,$this->i,strlen($k))===$k){$this->i+=strlen($k);return $v;}}
        if(preg_match('/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/A',$this->s,$m,0,$this->i)){$this->i+=strlen($m[0]);return new QaJsonNumber($m[0]);}
        self::fail();
    }
}
