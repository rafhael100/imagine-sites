<?php
declare(strict_types=1);

/**
 * The real Agents ledger and read-only CLI, with one simulated initial send.
 * Recovery gets only model/database configuration and never a provider key.
 */
$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Imagine\\Sites\\Production\\';
    if (!str_starts_with($class, $prefix)) return;
    $name = substr($class, strlen($prefix));
    if (preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/D', $name) !== 1) throw new RuntimeException();
    require_once $root.'/src/Production/'.$name.'.php';
});

use Imagine\Agents\Integration\OnepageResponsesProcessWorker as Worker;
use Imagine\Agents\Integration\OnepageResponsesStructuredBoundary as Boundary;
use Imagine\Sites\Production\BriefSnapshotInput;
use Imagine\Sites\Production\OnepageAgentTaskCandidate;
use Imagine\Sites\Production\OnepageProviderCopyCandidate as ProviderCopy;
use Imagine\Sites\Production\OnepageProviderProcessCandidate as Process;

$checks = 0;
$check = static function (bool $condition, string $name) use (&$checks): void {
    if (!$condition) throw new RuntimeException('OnePage provider recovery: '.$name);
    ++$checks;
};
$deny = static function (callable $call, string $code, string $name) use ($check): void {
    $denied = false;
    ob_start();
    try { $call(); } catch (RuntimeException $error) {
        $denied = $error->getMessage() === $code && $error->getPrevious() === null;
    } finally { $output = ob_get_clean(); }
    $check($denied && $output === '', $name);
};
$encode = static fn(mixed $value): string => json_encode($value,
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$checkout = getenv('IMAGINE_AGENTS_CHECKOUT');
$agentRoot = is_string($checkout) ? realpath($checkout) : false;
if ($agentRoot === false || !is_file($agentRoot.'/tools/onepage_responses_read_result.php')) {
    throw new RuntimeException('Pinned AI Agents recovery checkout is required through IMAGINE_AGENTS_CHECKOUT');
}
require_once $agentRoot.'/src/Integration/OnepageResponsesProcessWorker.php';
$configuredPhp = getenv('SITES_ONEPAGE_TRUSTED_PHP_EXECUTABLE');
$php = is_string($configuredPhp) && $configuredPhp !== '' ? $configuredPhp : PHP_BINARY;
$fixture = static function (string $name) use ($root): string {
    $bytes = file_get_contents($root.'/contracts/portal-sites/candidates/brief-production-v1/examples/'.$name);
    if (!is_string($bytes)) throw new RuntimeException('Missing committed fictional fixture');
    return $bytes;
};
$source = $fixture('onepage-brief.synthetic.json');
$manifest = json_decode($fixture('brief-snapshot.synthetic.json'), true, 16, JSON_THROW_ON_ERROR);
$manifest['payload']['sha256'] = hash('sha256', $source);
$manifest['payload']['sizeBytes'] = strlen($source);
$manifestBytes = $encode($manifest);
$brief = BriefSnapshotInput::fromJson($manifestBytes, $source);
$taskJson = OnepageAgentTaskCandidate::fromBrief($brief);
$model = 'model-fixture-only';
// The real read CLI refuses world-writable ancestors such as /tmp or a shared
// workspace mount. The fixture lives under the executor's private home by
// default; CI may explicitly select another already-private test parent.
$configuredParent = getenv('SITES_ONEPAGE_PRIVATE_TEST_ROOT');
$testParent = is_string($configuredParent) && $configuredParent !== '' ? $configuredParent : getenv('HOME');
if (!is_string($testParent) || ($testParent = realpath($testParent)) === false || !is_dir($testParent)) {
    throw new RuntimeException('Private recovery test parent is required');
}
$directory = $testParent.'/.onepage-provider-recovery-test-'.bin2hex(random_bytes(10));
if (!mkdir($directory, 0700)) throw new RuntimeException('Cannot create private recovery fixture');
$database = $directory.'/worker.sqlite';
if (!touch($database) || !chmod($database, 0600)) throw new RuntimeException('Cannot create fixture ledger');
$readEnvironment = ['IMAGINE_ONEPAGE_PROVIDER_MODEL' => $model, 'IMAGINE_ONEPAGE_PROVIDER_DB' => $database];
$savedEnvironment = [];
$worker = null;
$db = null;

try {
    $db = new PDO('sqlite:'.$database);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $worker = new Worker($db);
    $db->exec('CREATE TABLE fixture_provider_calls (id INTEGER PRIMARY KEY, send_count INTEGER NOT NULL)');
    $db->exec('INSERT INTO fixture_provider_calls VALUES (1,0)');
    $sendCount = static fn(): int => (int)$db->query('SELECT send_count FROM fixture_provider_calls WHERE id=1')->fetchColumn();
    $initialReceipt = '';
    $prepare = static fn(string $task, string $expectedModel): string => Boundary::request($task, $expectedModel);
    $initial = ProviderCopy::execute($manifestBytes, $source, 'Marca fictícia Sites', $model, $prepare,
        static function (string $task, string $expectedModel) use ($worker, $db, $encode, &$initialReceipt): string {
            $initialReceipt = $worker->execute($task, $expectedModel,
                static function () use ($db, $encode, $expectedModel): array {
                    $db->exec('UPDATE fixture_provider_calls SET send_count=send_count+1 WHERE id=1');
                    $copy = ['schemaVersion' => 'sites.ai-copy.v1', 'headline' => 'Revisão fictícia de bicicletas',
                        'description' => 'Exemplo de serviço inventado para conferir a recuperação do resultado.',
                        'callToAction' => 'Conheça a demonstração', 'benefits' => ['Orientação fictícia']];
                    $response = ['id' => 'resp_fixture_recovery_001', 'model' => $expectedModel, 'status' => 'completed',
                        'output' => [['type' => 'message', 'role' => 'assistant', 'status' => 'completed',
                            'content' => [['type' => 'output_text', 'text' => $encode($copy), 'annotations' => []]]]],
                        'usage' => ['input_tokens' => 112, 'output_tokens' => 84, 'total_tokens' => 196]];
                    return ['status' => 200, 'body' => $encode($response), 'requestId' => 'req_fixture_recovery_001'];
                });
            return $initialReceipt;
        });
    $check($sendCount() === 1 && $initial['taskJson'] === $taskJson,
        'one initial simulated attempt creates a real completed Agents receipt');

    // A persisted started claim represents a process lost before reconciliation.
    // Seed only this test state; no second provider attempt creates it.
    $pendingTask = json_decode($taskJson, true, 8, JSON_THROW_ON_ERROR);
    $pendingTask['taskRef'] = 'task-'.str_repeat('d', 32);
    $pendingJson = $encode($pendingTask);
    $pendingHash = hash('sha256', $pendingJson);
    $requestHash = hash('sha256', Boundary::request($pendingJson, $model));
    $clientId = 'onepage-'.hash('sha256', Worker::VERSION."\n".$pendingTask['taskRef']."\n".
        $pendingHash."\n".$model."\n".$requestHash);
    $insert = $db->prepare('INSERT INTO onepage_provider_runs
        (task_ref,task_sha256,model,request_sha256,client_request_id,status) VALUES (?,?,?,?,?,?)');
    $insert->execute([$pendingTask['taskRef'], $pendingHash, $model, $requestHash, $clientId, 'started']);
    $missingTask = $pendingTask; $missingTask['taskRef'] = 'task-'.str_repeat('e', 32);
    $missingJson = $encode($missingTask);
    $worker = null;
    if (!chmod($database, 0400)) throw new RuntimeException('Cannot make fixture ledger read-only');
    $ledgerHash = hash_file('sha256', $database);
    $readCalls = 0;
    $recover = static function (string $task, string $expectedModel) use (
        $agentRoot, $php, $readEnvironment, &$readCalls,
    ): string {
        ++$readCalls;
        return Process::recover($task, $expectedModel, $agentRoot, $php, $readEnvironment);
    };
    $recoveredReceipt = $recover($taskJson, $model);
    $check($recoveredReceipt === $initialReceipt, 'real read-only CLI returns the exact persisted receipt bytes');
    $restored = ProviderCopy::execute($manifestBytes, $source, 'Marca fictícia Sites', $model, $prepare, $recover);
    $check($restored['artifact']->html === $initial['artifact']->html &&
        $restored['artifact']->digest === $initial['artifact']->digest &&
        $restored['editorialJson'] === $initial['editorialJson'],
        'existing consumer renders the same HTML and editorial content after read-only recovery');
    $check($restored['evidence']['providerReceiptSha256'] === hash('sha256', $initialReceipt) &&
        $restored['evidence']['briefSha256'] === hash('sha256', $source) &&
        $restored['evidence']['canPublish'] === false,
        'recovery preserves original receipt/source provenance and no publishing authority');
    $check($readCalls === 2 && $sendCount() === 1, 'two reader subprocesses add no provider attempt');
    $deny(static fn() => $recover($pendingJson, $model), 'ONEPAGE_PROVIDER_RECONCILIATION_REQUIRED',
        'pending claim is propagated without fallback to execution');
    $deny(static fn() => $recover($missingJson, $model), 'ONEPAGE_PROVIDER_RESULT_NOT_FOUND',
        'absent task is propagated without creating or executing it');
    $check($sendCount() === 1 && (int)$db->query('SELECT count(*) FROM onepage_provider_runs')->fetchColumn() === 2,
        'pending and absent lookups leave attempts and rows unchanged');
    $check(hash_file('sha256', $database) === $ledgerHash,
        'completed, pending and absent lookups preserve the read-only database bytes');
    $absentDatabase = $readEnvironment; $absentDatabase['IMAGINE_ONEPAGE_PROVIDER_DB'] = $directory.'/missing.sqlite';
    $deny(static fn() => Process::recover($taskJson, $model, $agentRoot, $php, $absentDatabase),
        'ONEPAGE_PROVIDER_PROCESS_DENIED', 'missing database is sanitized as read denial');
    $check(!file_exists($absentDatabase['IMAGINE_ONEPAGE_PROVIDER_DB']), 'reader never creates a missing ledger');

    // A small inert checkout demonstrates the exact subprocess environment and
    // fixed receipt argument. It has no Agents code or HTTP transport.
    $stubRoot = $directory.'/environment-checkout';
    if (!mkdir($stubRoot, 0700) || !mkdir($stubRoot.'/tools', 0700)) throw new RuntimeException();
    $stub = $stubRoot.'/tools/onepage_responses_read_result.php';
    $write = static function (string $program) use ($stub): void {
        $bytes = "<?php\ndeclare(strict_types=1);\n".$program."\n";
        if (file_put_contents($stub, $bytes, LOCK_EX) !== strlen($bytes)) throw new RuntimeException();
    };
    $write(<<<'PHP'
$missing = true;
foreach (['ONEPAGE_PARENT_CANARY','OPENAI_API_KEY','IMAGINE_ONEPAGE_PROVIDER_API_KEY',
    'IMAGINE_ONEPAGE_PROVIDER_ENABLED','PHPRC','PHP_INI_SCAN_DIR','LD_PRELOAD','LD_LIBRARY_PATH'] as $key) {
    $value=getenv($key);
    if (is_string($value) && str_contains($value,'ONEPAGE_NONSECRET_PARENT_CANARY')) $missing=false;
}
file_put_contents(__DIR__.'/reader-launches','1');
echo json_encode(['mode'=>$argv[1]??null,'argc'=>$argc,'model'=>getenv('IMAGINE_ONEPAGE_PROVIDER_MODEL'),
    'database'=>getenv('IMAGINE_ONEPAGE_PROVIDER_DB'),'parentAbsent'=>$missing],JSON_THROW_ON_ERROR);
PHP);
    foreach (['ONEPAGE_PARENT_CANARY','OPENAI_API_KEY','IMAGINE_ONEPAGE_PROVIDER_API_KEY',
        'IMAGINE_ONEPAGE_PROVIDER_ENABLED','PHPRC','PHP_INI_SCAN_DIR','LD_PRELOAD','LD_LIBRARY_PATH'] as $key) {
        $savedEnvironment[$key]=getenv($key);
        putenv($key.'=ONEPAGE_NONSECRET_PARENT_CANARY');
    }
    try {
        $audit = json_decode(Process::recover($taskJson, $model, $stubRoot, $php, $readEnvironment), true, 8, JSON_THROW_ON_ERROR);
    } finally {
        foreach ($savedEnvironment as $key=>$value) putenv($value===false?$key:$key.'='.$value);
        $savedEnvironment=[];
    }
    $check($audit === ['mode'=>'receipt','argc'=>2,'model'=>$model,'database'=>$database,'parentAbsent'=>true],
        'reader receives fixed receipt argument and only its two explicit configuration values');
    unlink($stubRoot.'/tools/reader-launches');
    foreach (['IMAGINE_ONEPAGE_PROVIDER_API_KEY','IMAGINE_ONEPAGE_PROVIDER_ENABLED'] as $forbidden) {
        $extra=$readEnvironment; $extra[$forbidden]='not-permitted';
        $deny(static fn()=>Process::recover($taskJson,$model,$stubRoot,$php,$extra),
            'ONEPAGE_PROVIDER_PROCESS_DENIED','read configuration rejects execution capability: '.$forbidden);
    }
    $missingEnvironment=$readEnvironment; unset($missingEnvironment['IMAGINE_ONEPAGE_PROVIDER_DB']);
    $deny(static fn()=>Process::recover($taskJson,$model,$stubRoot,$php,$missingEnvironment),
        'ONEPAGE_PROVIDER_PROCESS_DENIED','reader requires both explicit environment fields');
    $relative=$readEnvironment; $relative['IMAGINE_ONEPAGE_PROVIDER_DB']='worker.sqlite';
    $deny(static fn()=>Process::recover($taskJson,$model,$stubRoot,$php,$relative),
        'ONEPAGE_PROVIDER_PROCESS_DENIED','relative reader database rejected');
    $deny(static fn()=>Process::recover($taskJson,'different-model',$stubRoot,$php,$readEnvironment),
        'ONEPAGE_PROVIDER_PROCESS_DENIED','reader cannot silently select a different model');
    $check(!is_file($stubRoot.'/tools/reader-launches'), 'invalid read configuration never starts a process');

    $parameters=(new ReflectionMethod(Process::class,'recover'))->getParameters();
    $check(count($parameters[0]->getAttributes(SensitiveParameter::class))===1 &&
        count($parameters[4]->getAttributes(SensitiveParameter::class))===1,
        'recovery task and environment retain SensitiveParameter protection');
    $write('fwrite(STDERR,"ONEPAGE_PROVIDER_RESULT_NOT_FOUND\n"); exit(1);');
    $deny(static fn()=>Process::recover($taskJson,$model,$stubRoot,$php,$readEnvironment),
        'ONEPAGE_PROVIDER_PROCESS_DENIED','not-found text with the wrong exit is not propagated');
    $write('fwrite(STDERR,"ONEPAGE_PROVIDER_DISABLED\n"); exit(1);');
    $deny(static fn()=>Process::recover($taskJson,$model,$stubRoot,$php,$readEnvironment),
        'ONEPAGE_PROVIDER_PROCESS_DENIED','recovery never treats disabled execution as a reader result');
    $write('fwrite(STDERR,"PRIVATE_SYNTHETIC_READ_DIAGNOSTIC\n"); exit(1);');
    $deny(static fn()=>Process::recover($taskJson,$model,$stubRoot,$php,$readEnvironment),
        'ONEPAGE_PROVIDER_PROCESS_DENIED','unexpected reader diagnostics are sanitized');
    $check($sendCount()===1 && hash_file('sha256',$database)===$ledgerHash,
        'all recovery checks finish without another send or ledger modification');
} finally {
    foreach ($savedEnvironment as $key=>$value) putenv($value===false?$key:$key.'='.$value);
    $worker=null; $db=null;
    $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory,
        FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());
    rmdir($directory);
}

echo 'ONEPAGE PROVIDER RECOVERY PASS: '.$checks.
    ' checks; real read-only Agents CLI + SQLite + renderer; ONE SIMULATED SEND; NO API CALL.'."\n";
