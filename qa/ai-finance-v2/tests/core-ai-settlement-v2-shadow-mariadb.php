<?php
declare(strict_types=1);

// Standalone integration suite for a disposable LOCAL database only. Never
// read Core config.php or connect to a production/test-shared wallet database.
require_once __DIR__ . '/../runtime/src/CoreAiSettlementV2ShadowStore.php';

function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    echo 'PASS: ' . $label . PHP_EOL;
}
function reject(callable $fn, string $message, string $label): void {
    try { $fn(); } catch (DomainException | InvalidArgumentException $e) {
        check($e->getMessage() === $message, $label);
        return;
    }
    throw new RuntimeException('FAIL (not rejected): ' . $label);
}
function allRows(PDO $db, string $table): array {
    $allowed = ['wallets','wallet_transactions','wallet_entries','usage_events','ai_settlement_v2_shadow_quotes','ai_settlement_v2_shadow_receipts'];
    if (!in_array($table, $allowed, true)) throw new LogicException('invalid fixture table');
    return $db->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
}

$dsn = getenv('MAGIC_AI_V2_STAGING_DSN') ?: '';
if (getenv('MAGIC_AI_V2_TEST_ALLOW') !== 'YES'
    || !preg_match('/\Amysql:(?:host=(?:127\.0\.0\.1|localhost)(?:;port=[0-9]{1,5})?|unix_socket=\/[A-Za-z0-9_\/.-]+);dbname=magic_ai_v2_test_[A-Za-z0-9_]+;charset=utf8mb4\z/D', $dsn)) {
    fwrite(STDERR, "REFUSED: set an explicit local dedicated empty magic_ai_v2_test_* database and MAGIC_AI_V2_TEST_ALLOW=YES.\n");
    exit(2);
}
$db = new PDO($dsn, getenv('MAGIC_AI_V2_STAGING_USER') ?: '', getenv('MAGIC_AI_V2_STAGING_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,
]);
$db->exec("SET time_zone='+00:00'");
$tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
if ($tables !== []) throw new RuntimeException('REFUSED: fixture database must be empty');

// Sentinel legacy ledger tables: proof that candidate does not change rows or types.
$db->exec('CREATE TABLE wallets (id BIGINT PRIMARY KEY,balance BIGINT NOT NULL,reserved_balance BIGINT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE wallet_transactions (id BIGINT PRIMARY KEY,amount BIGINT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE wallet_entries (id BIGINT PRIMARY KEY,amount BIGINT NOT NULL,balance_after BIGINT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE usage_events (id BIGINT PRIMARY KEY,magic_cost BIGINT NOT NULL) ENGINE=InnoDB');
$db->exec('INSERT INTO wallets VALUES (1,100,5)');
$db->exec('INSERT INTO wallet_transactions VALUES (1,15)');
$db->exec('INSERT INTO wallet_entries VALUES (1,15,100)');
$db->exec('INSERT INTO usage_events VALUES (1,15)');
$legacy = ['wallets','wallet_transactions','wallet_entries','usage_events'];
$before = []; foreach ($legacy as $table) $before[$table] = allRows($db, $table);

$migration = file_get_contents(__DIR__ . '/../migrations/2026-12-31-ai-settlement-v2-shadow.sql');
if (!is_string($migration)) throw new RuntimeException('migration_missing');
$migration = preg_replace('/^--.*$/m', '', $migration);
$statements = array_filter(array_map('trim', explode(';', (string)$migration)));
foreach ([1,2] as $pass) foreach ($statements as $statement) $db->exec($statement);
check(count($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM)) === 6, 'idempotent additive migration creates only two tables');
$store = new CoreAiSettlementV2ShadowStore($db);
$q = [
    'request_key'=>str_repeat('1',32),'application_code'=>'magic_ai','subject_public_id'=>'TESTOWNER001',
    'service_code'=>'ai.image','route_key'=>'avalai:fixture','provider_account_ref_hash'=>str_repeat('c',64),
    'policy_version'=>'toman-minor-v1','input_fingerprint'=>str_repeat('a',64),
    'estimate_minor'=>4000,'cap_minor'=>4500,'markup_bps'=>2000,
    'created_at'=>'2026-12-31 00:00:00.001','expires_at'=>'2026-12-31 00:01:00.001',
];
$one = $store->recordQuote($q);
$two = $store->recordQuote($q);
check(!$one['idempotent'] && $two['idempotent'] && $one['quote_fingerprint'] === $two['quote_fingerprint'], 'same quote replay');
check($one['mode']==='shadow' && $one['wallet_effect']==='none' && $one['cap_minor']==='4500', 'shadow only and string minor units');
foreach (['subject_public_id'=>'OTHEROWNER','markup_bps'=>1000,'route_key'=>'other:model','cap_minor'=>8000,'input_fingerprint'=>str_repeat('b',64)] as $key=>$value) {
    $bad=$q; $bad[$key]=$value;
    reject(fn()=>$store->recordQuote($bad), 'ai_shadow_quote_conflict', 'immutable quote '.$key);
}
$bad=$q; $bad['application_code']='msm';
reject(fn()=>$store->recordQuote($bad), 'ai_shadow_application_not_allowed', 'product scope denied');
$r = [
    'request_key'=>$q['request_key'],'application_code'=>'magic_ai','subject_public_id'=>$q['subject_public_id'],
    'quote_fingerprint'=>$one['quote_fingerprint'],'provider_account_ref_hash'=>$q['provider_account_ref_hash'],
    'provider_receipt_ref_hash'=>str_repeat('d',64),'evidence_hash'=>str_repeat('e',64),'evidence_source'=>'settled',
    'provider_cost_irt'=>'3200.0','provider_settled_at'=>'2026-12-31 00:01:30.001','observed_at'=>'2026-12-31 00:01:40.001',
];
$bad=$r; $bad['evidence_source']='estimated';
reject(fn()=>$store->recordSettledReceipt($bad), 'ai_shadow_receipt_unverified', 'estimate cannot be recorded as verified');
$bad=$r; $bad['subject_public_id']='OTHEROWNER';
reject(fn()=>$store->recordSettledReceipt($bad), 'ai_shadow_quote_conflict', 'cross-owner receipt denied');
$bad=$r; $bad['provider_account_ref_hash']=str_repeat('f',64);
reject(fn()=>$store->recordSettledReceipt($bad), 'ai_shadow_quote_conflict', 'cross-provider-account receipt denied');
$a=$store->recordSettledReceipt($r);
$replay=$r; $replay['provider_cost_irt']='3200.000000'; $replay['observed_at']='2026-12-31 00:02:00.001';
$b=$store->recordSettledReceipt($replay);
check(!$a['idempotent'] && $b['idempotent'] && $a['projected_charge_minor']==='3840' && $a['wallet_effect']==='none', 'receipt 3.84 MAGIC; normalized replay');
$bad=$r; $bad['provider_cost_irt']='3201';
reject(fn()=>$store->recordSettledReceipt($bad), 'ai_shadow_receipt_conflict', 'immutable receipt cost');
$q2=$q; $q2['request_key']=str_repeat('2',32); $q2['cap_minor']=4100;
$two=$store->recordQuote($q2);
$r2=$r; $r2['request_key']=$q2['request_key']; $r2['quote_fingerprint']=$two['quote_fingerprint'];
reject(fn()=>$store->recordSettledReceipt($r2), 'ai_shadow_receipt_conflict', 'provider receipt reuse across quotes denied');
$r2['provider_receipt_ref_hash']=str_repeat('9',64); $r2['provider_cost_irt']='5000';
$c=$store->recordSettledReceipt($r2);
check($c['cap_decision']==='over_cap' && $c['projected_charge_minor']==='6000' && $c['wallet_effect']==='none','above cap retained only as evidence');
check(count(allRows($db,'ai_settlement_v2_shadow_quotes'))===2 && count(allRows($db,'ai_settlement_v2_shadow_receipts'))===2,'duplicate requests did not multiply records');
foreach ($legacy as $table) check(allRows($db,$table)===$before[$table], 'legacy untouched: '.$table);
echo "PASS: isolated MariaDB shadow integration; no real wallet operated.\n";
