<?php
declare(strict_types=1);

// Standalone disposable synthetic SQL fixture only. Never load a Core config.
require_once __DIR__ . '/../runtime/src/CoreAiSettlementV2ShadowStore.php';
require_once __DIR__ . '/../runtime/src/CoreAiSettlementV2WalletEscrow.php';

function check(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $test);
    echo 'PASS: ' . $test . PHP_EOL;
}
function one(PDO $db, string $sql, array $params = []): array {
    $s=$db->prepare($sql); $s->execute($params); $r=$s->fetch(PDO::FETCH_ASSOC);
    if (!is_array($r)) throw new RuntimeException('fixture query produced no row');
    return $r;
}
function applySql(PDO $db, string $path): void {
    $raw=file_get_contents($path);
    if (!is_string($raw)) throw new RuntimeException('fixture_missing');
    $sql=preg_replace('/^\s*--[^\r\n]*$/m','',$raw);
    foreach (array_filter(array_map('trim', explode(';',(string)$sql))) as $statement) $db->exec($statement);
}
function connect(): PDO {
    $dsn=getenv('MAGIC_AI_V2_STAGING_DSN') ?: '';
    if (getenv('MAGIC_AI_V2_WALLET_TEST_ALLOW') !== 'YES'
        || !preg_match('/\Amysql:(?:host=(?:127\.0\.0\.1|localhost)(?:;port=[0-9]{1,5})?|unix_socket=\/[A-Za-z0-9_\/.-]+);dbname=magic_ai_v2_test_[A-Za-z0-9_]+;charset=utf8mb4\z/D', $dsn)) {
        fwrite(STDERR,"REFUSED: explicit disposable local magic_ai_v2_test_* database required.\n");
        exit(2);
    }
    $db=new PDO($dsn,getenv('MAGIC_AI_V2_STAGING_USER') ?: '',getenv('MAGIC_AI_V2_STAGING_PASSWORD') ?: '',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false,
    ]);
    $db->exec("SET time_zone='+00:00'");
    // Refuse ambiguous server-side database even if the DSN matched.
    $name=(string)$db->query('SELECT DATABASE()')->fetchColumn();
    if (!preg_match('/\Amagic_ai_v2_test_[A-Za-z0-9_]+\z/D',$name)) throw new RuntimeException('fixture_database_name_invalid');
    return $db;
}
function quote(CoreAiSettlementV2ShadowStore $store,string $request,string $subject,int $cap,bool $expired=false): array {
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $q=[
        'request_key'=>$request,'application_code'=>'magic_ai','subject_public_id'=>$subject,
        'service_code'=>'ai.image','route_key'=>'synthetic:fixture','provider_account_ref_hash'=>str_repeat('c',64),
        'policy_version'=>'toman-minor-v1','input_fingerprint'=>hash('sha256','input:'.$request),
        'estimate_minor'=>$cap,'cap_minor'=>$cap,'markup_bps'=>2000,
        'created_at'=>$now->modify($expired?'-20 minutes':'-30 seconds')->format('Y-m-d H:i:s.v'),
        'expires_at'=>$now->modify($expired?'-10 minutes':'+10 minutes')->format('Y-m-d H:i:s.v'),
    ];
    $q['quote_fingerprint']=$store->recordQuote($q)['quote_fingerprint'];
    return $q;
}
function receipt(CoreAiSettlementV2ShadowStore $store,array $q,string $irt,bool $backdated=false): string {
    $hash=hash('sha256','evidence:'.$q['request_key']);
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $store->recordSettledReceipt([
        'request_key'=>$q['request_key'],'application_code'=>'magic_ai','subject_public_id'=>$q['subject_public_id'],
        'quote_fingerprint'=>$q['quote_fingerprint'],'provider_account_ref_hash'=>$q['provider_account_ref_hash'],
        'provider_receipt_ref_hash'=>hash('sha256','receipt:'.$q['request_key']),'evidence_hash'=>$hash,
        'evidence_source'=>'settled','provider_cost_irt'=>$irt,
        'provider_settled_at'=>($backdated?$now->modify('-5 seconds'):$now)->format('Y-m-d H:i:s.v'),'observed_at'=>$now->format('Y-m-d H:i:s.v'),
    ]);
    return $hash;
}
function requestKey(string $label): string {return substr(hash('sha256','wallet-fixture-'.$label),0,32);}
function wallet(PDO $db,int $id): array {return one($db,'SELECT balance,reserved_balance,lifetime_credit,lifetime_debit FROM wallets WHERE id=?',[$id]);}
function whole(array $r,string $key): int {
    if (!array_key_exists($key,$r) || !preg_match('/\A[0-9]+\z/D',(string)$r[$key])) throw new RuntimeException('invalid response field '.$key);
    return (int)$r[$key];
}
function state(PDO $db): array {
    // Count and digest every table in the disposable fixture, including new V2 ledgers.
    $out=[];
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (!is_string($table)||!preg_match('/\A[a-z0-9_]+\z/D',$table)) throw new RuntimeException('fixture_table_invalid');
        $rows=$db->query('SELECT * FROM `'.$table.'`')->fetchAll();
        $json=array_map(static fn(array $r):string=>json_encode($r,JSON_THROW_ON_ERROR),$rows);
        sort($json,SORT_STRING); $out[$table]=$json;
    }
    return $out;
}
function rejects(PDO $db,callable $fn,string $label,string $expected): void {
    $before=state($db);
    try {$fn();} catch (DomainException|InvalidArgumentException $ex) {
        // A logical guard must roll back all writes. Never count unrelated
        // logical/runtime/DB exceptions as a passed expected rejection.
        check($ex->getMessage()===$expected && !$db->inTransaction() && state($db)===$before,$label.' (exact '.$expected.'; atomic rejection)');
        return;
    }
    throw new RuntimeException('FAIL (was not rejected): '.$label);
}
function sameReplay(PDO $db,callable $fn,string $label): array {
    $before=state($db); $r=$fn();
    check(($r['idempotent']??null)===true && state($db)===$before,$label);
    return $r;
}
function seed(PDO $db, int $subject, string $publicId,int $ai,int $msm,int $reserved,string $status='active',?int $merged=null): void {
    $q=$db->prepare('INSERT INTO subjects(id,public_id,status,merged_into_subject_id) VALUES(?,?,?,?)');
    $q->execute([$subject,$publicId,$status,$merged]);
    $q=$db->prepare("INSERT INTO wallets(id,public_id,subject_id,asset_id,balance,reserved_balance,lifetime_credit,lifetime_debit,status) VALUES(?,?,?,1,?,?,?,0,'active')");
    $q->execute([$subject,str_pad((string)$subject,26,'w',STR_PAD_LEFT),$subject,$ai+$msm,$reserved,$ai+$msm]);
    if ($reserved>0) {
        $q=$db->prepare("INSERT INTO usage_events(subject_id,product_id,status,magic_cost) VALUES(?,2,'reserved',?)");
        $q->execute([$subject,$reserved]);
    }
    $after=0;
    foreach ([1=>$ai,2=>$msm] as $app=>$amount) {
        if ($amount===0) continue;
        $after+=$amount; $txid=$subject*10+$app;
        $q=$db->prepare("INSERT INTO wallet_transactions(id,public_id,wallet_id,transaction_type,status,amount,direction,source_application_id,source_table,source_key,idempotency_key,reference_type,reference_id,description,metadata_json,occurred_at) VALUES(?,?,?,'admin_adjustment','posted',?,'credit',?,'fixture_seed',?,?, 'fixture_seed',?,'Synthetic fixture','{}',UTC_TIMESTAMP(3))");
        $source='fixture-'.$subject.'-'.$app; $q->execute([$txid,str_pad((string)$txid,26,'t',STR_PAD_LEFT),$subject,$amount,$app,$source,$source,$source]);
        $q=$db->prepare("INSERT INTO wallet_entries(transaction_id,wallet_id,asset_id,direction,amount,signed_amount,balance_after) VALUES(?,?,1,'credit',?,?,?)");
        $q->execute([$txid,$subject,$amount,$amount,$after]);
    }
}
function startWorker(string $operation,string $key,string $subject,?string $evidence=null): array {
    $args=[PHP_BINARY,__FILE__,'--worker',$operation,$key,$subject];
    if($evidence!==null)$args[]=$evidence;
    $proc=proc_open($args,[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new RuntimeException('fixture_cannot_spawn_worker');
    return [$proc,$pipes];
}
function readWorker(array $worker): array {
    [$proc,$pipes]=$worker;
    $output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);
    fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);
    if ($exit!==0) throw new RuntimeException('fixture_worker_failed: '.$errors);
    return json_decode((string)$output,true,512,JSON_THROW_ON_ERROR);
}
function workerMode(PDO $db,array $argv): void {
    if(!isset($argv[3],$argv[4])) throw new InvalidArgumentException('worker_args');
    // All workers require test guard + an existing synthetic fixture DB.
    if (one($db,"SELECT code FROM applications WHERE id=1")['code']!=='magic_ai') throw new RuntimeException('fixture_missing');
    $escrow=new CoreAiSettlementV2WalletEscrow($db);
    try {
        $r=match($argv[2]) {'reserve'=>$escrow->reserve($argv[3],$argv[4]),'release'=>$escrow->release($argv[3],$argv[4]),'capture'=>$escrow->capture($argv[3],$argv[4],$argv[5]??''),default=>throw new InvalidArgumentException('worker_operation')};
        echo json_encode(['ok'=>true,'result'=>$r],JSON_THROW_ON_ERROR);
    } catch (DomainException|InvalidArgumentException|LogicException $e) {echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_THROW_ON_ERROR);}
    catch (RuntimeException $e) {if ($e instanceof PDOException) throw $e;echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_THROW_ON_ERROR);}
}
$db=connect();
if (($argv[1]??null)==='--worker'){workerMode($db,$argv);exit(0);}
if ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM)!==[]) throw new RuntimeException('REFUSED: fixture database must be empty');
applySql($db,__DIR__.'/fixtures/ai-v2-escrow-legacy.sql');
// Fixtures are deliberately synthetic: no data or credentials copied from private Core.
$db->exec("INSERT INTO applications(id,code) VALUES(1,'magic_ai'),(2,'msm_site')");
$db->exec("INSERT INTO products(id,code) VALUES(1,'magic_ai'),(2,'msm')");
$db->exec("INSERT INTO credit_assets(id,code) VALUES(1,'MAGIC')");
$owner=str_repeat('A',26);$other=str_repeat('B',26);$merged=str_repeat('C',26);$race=str_repeat('D',26);$poor=str_repeat('E',26);$cross=str_repeat('F',26);$mismatch=str_repeat('G',26);$finalRace=str_repeat('H',26);$legacyRace=str_repeat('I',26);
seed($db,1,$owner,10,8,5); // primary: 10 AI + 8 MSM, 5 of MSM reserved
seed($db,2,$other,10,0,9); // historic MSM reserve exceeds MSM bucket: strict gate rejects inconsistent funding
seed($db,3,$merged,2,0,0,'merged',1);
seed($db,4,$race,5,0,0);
seed($db,5,$poor,0,10,0); // shared physical balance but zero AI credit
seed($db,6,$cross,0,10,0); // synthetic historical cross-product spend below
$db->exec("UPDATE wallets SET balance=9,lifetime_debit=1 WHERE id=6");
$db->exec("INSERT INTO wallet_transactions(id,public_id,wallet_id,transaction_type,status,amount,direction,source_application_id,source_table,source_key,idempotency_key,reference_type,reference_id,description,metadata_json,occurred_at) VALUES(69,'synthetic-cross-debit',6,'service_usage','posted',1,'debit',1,'fixture_history','cross-debit','cross-debit','fixture_history','cross-debit','synthetic historical donor spend','{}',UTC_TIMESTAMP(3))");
$db->exec("INSERT INTO wallet_entries(transaction_id,wallet_id,asset_id,direction,amount,signed_amount,balance_after) VALUES(69,6,1,'debit',1,-1,9)");
seed($db,7,$mismatch,5,0,0);
$db->exec('UPDATE wallets SET balance=6 WHERE id=7'); // synthetic direct inconsistency, not an actual prod write
seed($db,8,$finalRace,5,0,0);
seed($db,9,$legacyRace,5,4,2);
$legacyBefore=state($db);
$migrations=['2026-12-31-ai-settlement-v2-shadow.sql','2026-12-31-ai-settlement-v2-wallet-escrow.sql'];
foreach ([1,2] as $pass) foreach ($migrations as $migration) applySql($db,__DIR__.'/../migrations/'.$migration);
$afterSchema=state($db);
foreach ($legacyBefore as $table=>$rows) check($afterSchema[$table]===$rows,'additive migration retains synthetic legacy rows: '.$table);
$store=new CoreAiSettlementV2ShadowStore($db);
$escrow=new CoreAiSettlementV2WalletEscrow($db);

// Reserve ceiling 4.5 MAGIC from the legacy whole-Magic wallet; actual cost 3.84.
$q=quote($store,requestKey('3840'),$owner,4500);
$r=$escrow->reserve($q['request_key'],$owner);
check(($r['status']??null)==='reserved' && ($r['idempotent']??null)===false && whole($r,'funded_whole')===5 && whole($r,'held_minor')===5000 && whole($r,'cap_minor')===4500,'reserve 4.5 cap backed by exactly 5 whole MAGIC');
check(whole(wallet($db,1),'balance')===13 && whole(wallet($db,1),'reserved_balance')===5,'whole ledger funding debited; pre-existing MSM reservation untouched');
sameReplay($db,fn()=>$escrow->reserve($q['request_key'],$owner),'reserve replay does not multiply funding');
rejects($db,fn()=>$escrow->reserve($q['request_key'],$other),'cross-subject reserve rejected','ai_v2_wallet_quote_owner_conflict');
rejects($db,fn()=>$escrow->capture($q['request_key'],$owner,str_repeat('0',64)),'capture missing settled receipt rejected','ai_v2_wallet_receipt_unverified');
$evidence=receipt($store,$q,'3200.000000');
rejects($db,fn()=>$escrow->capture($q['request_key'],$other,$evidence),'cross-subject capture rejected','ai_v2_wallet_quote_owner_conflict');
rejects($db,fn()=>$escrow->release($q['request_key'],$other),'cross-subject release rejected','ai_v2_wallet_quote_owner_conflict');
rejects($db,fn()=>$escrow->capture($q['request_key'],$owner,str_repeat('0',64)),'evidence hash mismatch rejected','ai_v2_wallet_receipt_unverified');
rejects($db,fn()=>$escrow->release($q['request_key'],$owner),'verified within-cap receipt cannot bypass capture through release','ai_v2_wallet_settled_receipt_exists');
$c=$escrow->capture($q['request_key'],$owner,$evidence);
check(($c['status']??null)==='captured' && whole($c,'actual_minor')===3840 && whole($c,'returned_whole')===1 && whole($c,'liquid_minor')===160 && whole($c,'held_minor')===0,'capture exactly 3.84, return 1 whole and retain 0.16 MAGIC');
check(whole(wallet($db,1),'balance')===14 && whole(wallet($db,1),'reserved_balance')===5,'legacy wallet after fractional charge: 14 whole, MSM hold 5 unchanged');
sameReplay($db,fn()=>$escrow->capture($q['request_key'],$owner,$evidence),'capture replay does not multiply charge');
rejects($db,fn()=>$escrow->capture($q['request_key'],$owner,str_repeat('f',64)),'wrong evidence on completed capture rejected','ai_v2_wallet_receipt_unverified');
rejects($db,fn()=>$escrow->release($q['request_key'],$owner),'captured hold cannot be released again','ai_v2_wallet_terminal_conflict');

// Concurrent outstanding requests use backed carry first. Release in reverse
// funding order and normalize account-wide fractional residuals correctly.
$b=quote($store,requestKey('carry-100'),$owner,100);
$d=quote($store,requestKey('carry-700'),$owner,700);
$rb=$escrow->reserve($b['request_key'],$owner);
check(whole($rb,'funded_whole')===0 && whole($rb,'liquid_minor')===60 && whole($rb,'held_minor')===100,'carry-only reservation 0.1 MAGIC has no whole debit');
$rd=$escrow->reserve($d['request_key'],$owner);
check(whole($rd,'funded_whole')===1 && whole($rd,'liquid_minor')===0 && whole($rd,'held_minor')===1160,'second overlapping hold funds one whole and uses remaining 60 carry');
$releaseB=$escrow->release($b['request_key'],$owner);
check(($releaseB['status']??null)==='released' && whole($releaseB,'liquid_minor')===100 && whole($releaseB,'held_minor')===1060,'release carry-only hold while other remains active');
$releaseD=$escrow->release($d['request_key'],$owner);
check(whole($releaseD,'returned_whole')===1 && whole($releaseD,'liquid_minor')===160 && whole($releaseD,'held_minor')===0 && whole(wallet($db,1),'balance')===14,'release normalizes pooled carry, restores one whole without extra cost');
sameReplay($db,fn()=>$escrow->release($d['request_key'],$owner),'release replay cannot double-refund');

// Over-cap receipt is retained as evidence, never captured. Full funding recovered.
$o=quote($store,requestKey('over-cap'),$owner,500);
$escrow->reserve($o['request_key'],$owner);
$over=receipt($store,$o,'500'); // final quote cost 600 minor
rejects($db,fn()=>$escrow->capture($o['request_key'],$owner,$over),'over-cap receipt cannot debit or capture','ai_settlement_cap_exceeded');
$released=$escrow->release($o['request_key'],$owner);
check(($released['status']??null)==='released' && whole($released,'liquid_minor')===160 && whole($released,'held_minor')===0 && whole(wallet($db,1),'balance')===14,'over-cap release returns all previously funded credit');

$ins=quote($store,requestKey('insufficient-ai'),$owner,6161);
rejects($db,fn()=>$escrow->reserve($ins['request_key'],$owner),'AI-scoped balance insufficient even though shared wallet can fund','ai_v2_wallet_insufficient_scoped');
$ins2=quote($store,requestKey('insufficient-physical'),$other,2000);
rejects($db,fn()=>$escrow->reserve($ins2['request_key'],$other),'inconsistent legacy reservation fails closed without consuming physical reserved balance','ai_v2_ledger_reservation_mismatch');
$ins3=quote($store,requestKey('cross-product'),$poor,100);
rejects($db,fn()=>$escrow->reserve($ins3['request_key'],$poor),'MSM-only user cannot fund AI hold from another product','ai_v2_wallet_insufficient_scoped');
$invalid=quote($store,requestKey('merged'),$merged,1500);
rejects($db,fn()=>$escrow->reserve($invalid['request_key'],$merged),'merged/noncanonical subject cannot establish escrow','ai_v2_wallet_owner_not_canonical');
$missing=quote($store,requestKey('unknown'),str_repeat('Z',26),100);
rejects($db,fn()=>$escrow->reserve($missing['request_key'],str_repeat('Z',26)),'unknown subject cannot establish escrow','ai_v2_wallet_owner_not_canonical');

$expired=quote($store,requestKey('expired-quote'),$owner,500,true);
rejects($db,fn()=>$escrow->reserve($expired['request_key'],$owner),'expired quote cannot fund','ai_v2_wallet_quote_expired_or_future');
$premature=quote($store,requestKey('receipt-before-hold'),$owner,500);
receipt($store,$premature,'250');
rejects($db,fn()=>$escrow->reserve($premature['request_key'],$owner),'settled receipt predating reservation cannot fund a new hold','ai_v2_wallet_receipt_precedes_reservation');
$bad=quote($store,requestKey('historical-cross-product'),$cross,500);
rejects($db,fn()=>$escrow->reserve($bad['request_key'],$cross),'historical cross-product spending excluded from activation','ai_v2_ledger_historical_cross_product');
$bad=quote($store,requestKey('balance-mismatch'),$mismatch,500);
rejects($db,fn()=>$escrow->reserve($bad['request_key'],$mismatch),'ledger and physical balance mismatch fails closed','ai_v2_ledger_balance_mismatch');

// Reject an unbacked carry mutation even when the changed carry is below 1000.
$tamper=quote($store,requestKey('unbacked-carry'),$owner,100);
$db->exec('UPDATE ai_settlement_v2_wallet_accounts SET liquid_minor=161 WHERE wallet_id=1');
rejects($db,fn()=>$escrow->reserve($tamper['request_key'],$owner),'unbacked liquid carry fails journal reconciliation','ai_v2_wallet_journal_aggregate_mismatch');
$db->exec('UPDATE ai_settlement_v2_wallet_accounts SET liquid_minor=160 WHERE wallet_id=1');
$oldReceipt=quote($store,requestKey('pre-funding-receipt'),$owner,100);
$escrow->reserve($oldReceipt['request_key'],$owner);
$oldEvidence=receipt($store,$oldReceipt,'100',true);
rejects($db,fn()=>$escrow->capture($oldReceipt['request_key'],$owner,$oldEvidence),'receipt settled before funding rejected even if recorded later','ai_v2_wallet_receipt_precedes_funding');
$escrow->release($oldReceipt['request_key'],$owner); // over-cap observation remains uncharged
$zero=quote($store,requestKey('zero-cost'),$owner,0);
$escrow->reserve($zero['request_key'],$owner);
$zeroEvidence=receipt($store,$zero,'0');
$zeroResult=$escrow->capture($zero['request_key'],$owner,$zeroEvidence);
check(whole($zeroResult,'actual_minor')===0 && whole($zeroResult,'liquid_minor')===160 && $zeroResult['funding_tx_id']===null && $zeroResult['return_tx_id']===null,'zero costs create no legacy postings and preserve carry');

// A synthetic whole-MAGIC writer acquires the same wallet lock before V2.
// V2 must see the writer's newly committed product ledger, not a stale snapshot.
$competing=quote($store,requestKey('legacy-writer-race'),$legacyRace,4000);
$db->beginTransaction();
one($db,'SELECT id FROM wallets WHERE id=9 FOR UPDATE');
$waiting=startWorker('reserve',$competing['request_key'],$legacyRace);
usleep(180000);
check(proc_get_status($waiting[0])['running'],'V2 waits for an independently locked physical wallet');
$db->exec('UPDATE wallets SET balance=7,lifetime_debit=2 WHERE id=9');
$db->exec("INSERT INTO wallet_transactions(public_id,wallet_id,transaction_type,status,amount,direction,source_application_id,source_table,source_key,idempotency_key,reference_type,reference_id,description,metadata_json,occurred_at) VALUES('synthetic-legacy-race',9,'service_usage','posted',2,'debit',1,'fixture_legacy','legacy-race','legacy-race','fixture_legacy','legacy-race','synthetic old-path posting','{}',UTC_TIMESTAMP(3))");
$legacyTx=$db->lastInsertId();$st=$db->prepare("INSERT INTO wallet_entries(transaction_id,wallet_id,asset_id,direction,amount,signed_amount,balance_after) VALUES(?,9,1,'debit',2,-2,7)");$st->execute([$legacyTx]);
$db->commit();
$legacyResult=readWorker($waiting);
check($legacyResult['ok']===false && $legacyResult['error']==='ai_v2_wallet_insufficient_scoped' && whole(wallet($db,9),'balance')===7 && whole(wallet($db,9),'reserved_balance')===2,'current same-PDO projection sees prior legacy debit and preserves other-product reservation');

// Two independent PHP processes/DB connections race for the same 5-MAGIC wallet.
$a=quote($store,requestKey('race-1'),$race,4000);$b=quote($store,requestKey('race-2'),$race,4000);
$workers=[startWorker('reserve',$a['request_key'],$race),startWorker('reserve',$b['request_key'],$race)];
$results=array_map('readWorker',$workers);
$winners=array_keys(array_filter($results,static fn(array $r):bool=>$r['ok']===true));
check(count($winners)===1 && count(array_filter($results,static fn(array $r):bool=>$r['ok']===false && $r['error']==='ai_v2_wallet_insufficient_scoped'))===1 && whole(wallet($db,4),'balance')===1,'cross-connection competing reservations: only one funded; exact insufficient scoped guard; no overdraft');
$winner=[$a,$b][$winners[0]];
// Replay same pending request concurrently. No additional debit, both idempotent.
$workers=[startWorker('reserve',$winner['request_key'],$race),startWorker('reserve',$winner['request_key'],$race)];
$results=array_map('readWorker',$workers);
check(count(array_filter($results,static fn(array $r):bool=>$r['ok']===true && $r['result']['idempotent']===true))===2 && whole(wallet($db,4),'balance')===1,'concurrent identical reserve is idempotent');
$workers=[startWorker('release',$winner['request_key'],$race),startWorker('release',$winner['request_key'],$race)];
$results=array_map('readWorker',$workers);
check(count(array_filter($results,static fn(array $r):bool=>$r['ok']===true&&$r['result']['idempotent']===true))===1 && count(array_filter($results,static fn(array $r):bool=>$r['ok']===true))===2 && whole(wallet($db,4),'balance')===5,'concurrent identical release recovers funding exactly once');

// Rollback at the final journal write: funding and hold must disappear together.
$fault=quote($store,requestKey('rollback-at-journal'),$race,4000);
$db->exec("CREATE TRIGGER synthetic_journal_failure BEFORE INSERT ON ai_settlement_v2_wallet_journal FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic rollback test'");
$before=state($db);$failed=false;
try {$escrow->reserve($fault['request_key'],$race);} catch(PDOException $e) {$failed=($e->errorInfo[0]??null)==='45000';}
check($failed && !$db->inTransaction() && state($db)===$before,'injected journal insertion failure rolls back funding, hold, and account atomically');
$db->exec('DROP TRIGGER synthetic_journal_failure');
$escrow->reserve($fault['request_key'],$race);
$hash=receipt($store,$fault,'2000'); // actual 2400 minor, one whole returned + 600 carry
$workers=[startWorker('capture',$fault['request_key'],$race,$hash),startWorker('capture',$fault['request_key'],$race,$hash)];
$results=array_map('readWorker',$workers);
check(count(array_filter($results,static fn(array $r):bool=>$r['ok']===true&&$r['result']['idempotent']===true))===1 && count(array_filter($results,static fn(array $r):bool=>$r['ok']===true))===2 && whole(wallet($db,4),'balance')===2,'concurrent identical capture succeeds exactly once after atomic rollback and retry');

// With a within-cap settled receipt, release must lose regardless of ordering.
$end=quote($store,requestKey('capture-release-race'),$finalRace,2500);
$escrow->reserve($end['request_key'],$finalRace);
$hash=receipt($store,$end,'2000');
$workers=[startWorker('capture',$end['request_key'],$finalRace,$hash),startWorker('release',$end['request_key'],$finalRace)];
$raceResult=array_map('readWorker',$workers);
check($raceResult[0]['ok']===true && $raceResult[0]['result']['status']==='captured' && $raceResult[1]['ok']===false && in_array($raceResult[1]['error'],['ai_v2_wallet_settled_receipt_exists','ai_v2_wallet_terminal_conflict'],true),'capture vs release race never refunds verified successful receipt');
check(whole(wallet($db,8),'balance')===2 && whole($raceResult[0]['result'],'liquid_minor')===600,'capture vs release conserved 2.4 MAGIC charge');

// Independent accounting assertions not based on API response.
$accounts=$db->query('SELECT * FROM ai_settlement_v2_wallet_accounts ORDER BY wallet_id')->fetchAll();
foreach ($accounts as $account) {
    $walletId=whole($account,'wallet_id');$w=wallet($db,$walletId);
    check(whole($account,'liquid_minor')<1000 && whole($account,'held_minor')===0,'normalized zero outstanding escrow for wallet '.$walletId);
    $used=one($db,"SELECT COALESCE(SUM(actual_minor),0) AS spent FROM ai_settlement_v2_wallet_holds WHERE wallet_id=? AND status='captured'",[$walletId]);
    $initial=match($walletId){1=>18,2=>10,3=>2,4=>5,5=>10,8=>5};
    check($initial*1000===whole($w,'balance')*1000+whole($account,'liquid_minor')+whole($account,'held_minor')+whole($used,'spent'),'whole wallet + carry + held + spent conservation wallet '.$walletId);
}
$journal=$db->query('SELECT * FROM ai_settlement_v2_wallet_journal')->fetchAll();
foreach ($journal as $entry) {
    $sum=(int)$entry['delta_wallet_whole']*1000+(int)$entry['delta_liquid_minor']+(int)$entry['delta_held_minor']+(int)$entry['delta_spent_minor'];
    check($sum===0,'journal transition conservation '.$entry['request_key'].'/'.$entry['transition']);
    if ((int)$entry['delta_wallet_whole']!==0) {
        $tx=one($db,'SELECT wt.amount,wt.direction,wt.wallet_id,wt.source_application_id,we.signed_amount,we.amount AS entry_amount,we.wallet_id AS entry_wallet,we.balance_after FROM wallet_transactions wt JOIN wallet_entries we ON we.transaction_id=wt.id WHERE wt.id=?',[$entry['ledger_tx_id']]);
        check((int)$tx['signed_amount']===(int)$entry['delta_wallet_whole'] && (int)$tx['amount']===abs((int)$entry['delta_wallet_whole']) && (int)$tx['entry_amount']===(int)$tx['amount'] && (int)$tx['wallet_id']===(int)$tx['entry_wallet'] && (int)$tx['source_application_id']===1,'V2 nonzero whole transition has exact legacy transaction and entry');
    } else check($entry['ledger_tx_id']===null,'zero whole delta creates no phantom legacy posting');
}
check(whole(wallet($db,2),'balance')===10 && whole(wallet($db,2),'reserved_balance')===9 && whole(wallet($db,3),'balance')===2 && whole(wallet($db,5),'balance')===10,'unrelated, rejected, merged and non-AI fixture wallets unchanged');
check(whole(wallet($db,6),'balance')===9 && whole(wallet($db,7),'balance')===6,'deliberately inconsistent historical wallets not modified by rejected V2 requests');
$initialLegacyRows=$legacyBefore['usage_events'];$finalLegacyRows=state($db)['usage_events'];
check($initialLegacyRows===$finalLegacyRows,'legacy reserved usage_event rows unchanged');
echo 'PASS: isolated fractional wallet escrow integration, concurrency, immutable accounting journal and legacy reservation compatibility'.PHP_EOL;
