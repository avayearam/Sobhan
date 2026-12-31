<?php
declare(strict_types=1);

// Run after the isolated fixture suite in the same disposable local database.
// This verifies concurrent replay of an identical quote and receipt. There is
// deliberately no connection to a real Core DB or wallet posting API.
require_once __DIR__ . '/../runtime/src/CoreAiSettlementV2ShadowStore.php';

function fixtureDb(): PDO {
    $dsn = getenv('MAGIC_AI_V2_STAGING_DSN') ?: '';
    if (getenv('MAGIC_AI_V2_TEST_ALLOW') !== 'YES'
        || !preg_match('/\Amysql:(?:host=(?:127\.0\.0\.1|localhost)(?:;port=[0-9]{1,5})?|unix_socket=\/[A-Za-z0-9_\/.-]+);dbname=magic_ai_v2_test_[A-Za-z0-9_]+;charset=utf8mb4\z/D', $dsn)) {
        throw new RuntimeException('REFUSED: isolated test DB required');
    }
    $pdo = new PDO($dsn, getenv('MAGIC_AI_V2_STAGING_USER') ?: '', getenv('MAGIC_AI_V2_STAGING_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $pdo->exec("SET time_zone='+00:00'");
    return $pdo;
}
function quoteFixture(): array {
    return [
        'request_key'=>str_repeat('3',32),'application_code'=>'magic_ai','subject_public_id'=>'TESTOWNER001',
        'service_code'=>'ai.image','route_key'=>'avalai:fixture','provider_account_ref_hash'=>str_repeat('c',64),
        'policy_version'=>'toman-minor-v1','input_fingerprint'=>str_repeat('8',64),
        'estimate_minor'=>4000,'cap_minor'=>4500,'markup_bps'=>2000,
        'created_at'=>'2026-12-31 00:00:00.001','expires_at'=>'2026-12-31 00:01:00.001',
    ];
}
function receiptFixture(array $q, string $fingerprint): array {
    return [
        'request_key'=>$q['request_key'],'application_code'=>'magic_ai','subject_public_id'=>$q['subject_public_id'],
        'quote_fingerprint'=>$fingerprint,'provider_account_ref_hash'=>$q['provider_account_ref_hash'],
        'provider_receipt_ref_hash'=>str_repeat('7',64),'evidence_hash'=>str_repeat('6',64),'evidence_source'=>'settled',
        'provider_cost_irt'=>'3200.000000','provider_settled_at'=>'2026-12-31 00:01:30.001','observed_at'=>'2026-12-31 00:01:40.001',
    ];
}
function fixtureRows(PDO $pdo): array {
    $rows = [];
    foreach (['wallets','wallet_transactions','wallet_entries','usage_events'] as $table) {
        $rows[$table] = $pdo->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll();
    }
    return $rows;
}
function guardedReplay(callable $fn): array {
    for ($i=0; $i<5; $i++) {
        try { return $fn(); } catch (PDOException $e) {
            if ($i===4 || !in_array((int)($e->errorInfo[1]??0), [1205,1213], true)) throw $e;
            // Retry the exact immutable request after transaction rollback.
            usleep(random_int(10000,50000));
        }
    }
    throw new LogicException('retry_unreachable');
}
if (($argv[1]??'') === '--worker') {
    $pdo=fixtureDb();
    $store = new CoreAiSettlementV2ShadowStore($pdo);
    $q=quoteFixture();
    $reservation=guardedReplay(fn()=>$store->recordQuote($q));
    $receipt=receiptFixture($q, $reservation['quote_fingerprint']);
    $result=guardedReplay(fn()=>$store->recordSettledReceipt($receipt));
    if ($result['wallet_effect']!=='none' || $result['projected_charge_minor']!=='3840') throw new RuntimeException('unexpected_result');
    echo json_encode(['quote_new'=>!$reservation['idempotent'],'receipt_new'=>!$result['idempotent']], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}
$pdo=fixtureDb();
$before=fixtureRows($pdo);
if (count($before['wallets'])!==1 || (int)$before['wallets'][0]['balance']!==100) throw new RuntimeException('REFUSED: sentinel fixture must exist');
if ((int)$pdo->query('SELECT COUNT(*) FROM ai_settlement_v2_shadow_quotes')->fetchColumn()!==2
    || (int)$pdo->query('SELECT COUNT(*) FROM ai_settlement_v2_shadow_receipts')->fetchColumn()!==2) {
    throw new RuntimeException('REFUSED: expected prior fresh fixture');
}
$workers=[];
for ($i=0;$i<8;$i++) {
    $proc=proc_open([PHP_BINARY,__FILE__,'--worker'], [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes);
    if (!is_resource($proc)) throw new RuntimeException('worker_start_failed');
    fclose($pipes[0]);
    $workers[] = [$proc,$pipes[1],$pipes[2]];
}
$newQ=0;$newR=0;
foreach ($workers as [$proc,$out,$err]) {
    $stdout=stream_get_contents($out); $stderr=stream_get_contents($err);
    fclose($out);fclose($err);
    $status=proc_close($proc);
    if ($status!==0) throw new RuntimeException('worker_failed: '.substr((string)$stderr,0,500));
    $j=json_decode((string)$stdout,true,512,JSON_THROW_ON_ERROR);
    $newQ+=(int)$j['quote_new'];$newR+=(int)$j['receipt_new'];
}
if ($newQ!==1 || $newR!==1) throw new RuntimeException('concurrent_duplicate');
if ((int)$pdo->query('SELECT COUNT(*) FROM ai_settlement_v2_shadow_quotes')->fetchColumn()!==3
    || (int)$pdo->query('SELECT COUNT(*) FROM ai_settlement_v2_shadow_receipts')->fetchColumn()!==3) {
    throw new RuntimeException('concurrent_duplicate_rows');
}
if (fixtureRows($pdo)!==$before) throw new RuntimeException('legacy_changed');
echo "PASS: eight simultaneous clients, one immutable quote, one receipt, no legacy ledger change.\n";
