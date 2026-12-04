<?php
declare(strict_types=1);

/**
 * Cross-repository integration with the actual Agents worker in fresh PHP
 * processes, durable SQLite, the native Sites renderer and loopback HTTP.
 * The provider response and buyer session are fixtures, not real identities.
 * No API call, credential, real briefing, publication or Portal approval.
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('ONEPAGE_PROVIDER_INTEGRATION_DENIED');
$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Imagine\\Sites\\Production\\';
    if (!str_starts_with($class, $prefix)) return;
    $name = substr($class, strlen($prefix));
    if (preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/D', $name) !== 1) throw new RuntimeException();
    require_once $root.'/src/Production/'.$name.'.php';
});

use Imagine\Agents\Integration\OnepageResponsesStructuredBoundary as Boundary;
use Imagine\Sites\Production\BriefSnapshotInput;
use Imagine\Sites\Production\OnepageProviderCopyCandidate as ProviderCopy;
use Imagine\Sites\Production\OnepageReviewHandoffCandidate;

$checkout = getenv('IMAGINE_AGENTS_CHECKOUT');
$agentRoot = is_string($checkout) ? realpath($checkout) : false;
if ($agentRoot === false || !is_file($agentRoot.'/src/Integration/OnepageResponsesProcessWorker.php')) {
    throw new RuntimeException('Pinned AI Agents checkout is required through IMAGINE_AGENTS_CHECKOUT');
}
require_once $agentRoot.'/src/Integration/OnepageResponsesProcessWorker.php';
require_once __DIR__.'/fixtures/onepage-r04-loopback.php';

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException('OnePage provider integration: '.$message);
    ++$checks;
};
$deny = static function (callable $call, string $message) use ($check): void {
    $denied = false;
    ob_start();
    try { $call(); } catch (RuntimeException $error) {
        $denied = $error->getMessage() === 'ONEPAGE_PROVIDER_COPY_DENIED' && $error->getPrevious() === null;
    } finally {
        $output = ob_get_clean();
    }
    $check($denied && $output === '', $message);
};
$encode = static fn(mixed $value): string => json_encode($value,
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
$model = 'model-fixture-only';
$directory = sys_get_temp_dir().'/sites-provider-integration-'.bin2hex(random_bytes(10));
if (!mkdir($directory, 0700)) throw new RuntimeException('Could not prepare private integration state');
$database = $directory.'/worker.sqlite';
if (!touch($database) || !chmod($database, 0600)) throw new RuntimeException('Could not prepare fixture ledger');

// Do not inherit provider credentials or the production CLI enablement flag.
$environment = [
    'IMAGINE_AGENTS_CHECKOUT' => $agentRoot,
    'SITES_ONEPAGE_PROVIDER_FIXTURE' => '1',
    'SITES_ONEPAGE_PROVIDER_FIXTURE_DB' => $database,
];
foreach (['PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'] as $name) {
    $value = getenv($name);
    if (is_string($value)) $environment[$name] = $value;
}
$processIds = [];
$receipts = [];
$prepareCalls = 0;
$workerCalls = 0;
$prepare = static function (string $taskJson, string $expectedModel) use (&$prepareCalls): string {
    ++$prepareCalls;
    return Boundary::request($taskJson, $expectedModel);
};
$worker = static function (string $taskJson, string $expectedModel) use (
    $environment, $root, $model, &$workerCalls, &$processIds, &$receipts,
): string {
    if ($expectedModel !== $model || strlen($taskJson) > 2048) throw new RuntimeException();
    ++$workerCalls;
    $pipes = [];
    $process = proc_open([PHP_BINARY, $root.'/tests/fixtures/onepage-provider-fixture-worker.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $environment);
    if (!is_resource($process)) throw new RuntimeException('Could not start fixture worker');
    $stdout = ''; $stderr = ''; $exit = null;
    try {
        $status = proc_get_status($process);
        $processIds[] = $status['pid'];
        if (fwrite($pipes[0], $taskJson) !== strlen($taskJson)) throw new RuntimeException();
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = microtime(true) + 5;
        while (true) {
            $stdout .= stream_get_contents($pipes[1], 8193 - strlen($stdout));
            $stderr .= stream_get_contents($pipes[2], 1025 - strlen($stderr));
            if (strlen($stdout) > 8192 || strlen($stderr) > 1024 || microtime(true) >= $deadline) {
                throw new RuntimeException('Fixture process exceeded bounded contract');
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exit = $status['exitcode'];
                $stdout .= stream_get_contents($pipes[1], 8193 - strlen($stdout));
                $stderr .= stream_get_contents($pipes[2], 1025 - strlen($stderr));
                break;
            }
            usleep(10000);
        }
        if ($exit !== 0 || $stderr !== '' || $stdout === '' || strlen($stdout) > 8192) {
            throw new RuntimeException('Fixture worker did not return a single bounded receipt');
        }
        $receipts[] = $stdout;
        return $stdout;
    } finally {
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        if ($exit === null) proc_terminate($process);
        proc_close($process);
    }
};

$db = null;
try {
    $result = ProviderCopy::execute($manifestBytes, $source, 'Marca fictícia Sites', $model, $prepare, $worker);
    $evidence = $result['evidence'];
    $task = json_decode($result['taskJson'], true, 8, JSON_THROW_ON_ERROR);
    $receipt = json_decode($receipts[0], true, 16, JSON_THROW_ON_ERROR);
    $check($prepareCalls === 1 && $workerCalls === 1 && count($processIds) === 1,
        'one prepared request and one separate Agents process');
    $check($evidence['executionMode'] === 'validated-provider-receipt' &&
        $receipt['schemaVersion'] === 'sites.onepage-provider-response.v1',
        'consumer validates the distinct provider receipt contract');
    $check($evidence['orderRef'] === $brief->orderRef && $evidence['tenantRef'] === $brief->tenantRef &&
        $evidence['siteRef'] === $brief->siteRef && $evidence['sourceVersion'] === $brief->sourceVersion,
        'same immutable fictional order and site remain selected');
    $check($receipt['taskRef'] === $task['taskRef'] &&
        $receipt['correlationRef'] === $task['correlationRef'] &&
        $receipt['briefRevision'] === $brief->briefRevision &&
        $receipt['briefSha256'] === hash('sha256', $source),
        'receipt binds the exact task and briefing revision across processes');
    $check($evidence['manifestSha256'] === hash('sha256', $manifestBytes) &&
        $evidence['taskSha256'] === hash('sha256', $result['taskJson']) &&
        $evidence['providerReceiptSha256'] === hash('sha256', $receipts[0]),
        'source, task and receipt digests retain their original bytes');
    $check($evidence['requestSha256'] === hash('sha256', Boundary::request($result['taskJson'], $model)) &&
        $evidence['providerModel'] === $model && $evidence['inputTokens'] === 112 &&
        $evidence['outputTokens'] === 84, 'measured fixture usage and prepared request match');
    $check($evidence['acceptedCopySha256'] === hash('sha256', $result['acceptedCopyJson']) &&
        $receipt['copySha256'] === $evidence['acceptedCopySha256'] &&
        $evidence['editorialSha256'] === hash('sha256', $result['editorialJson']) &&
        $evidence['htmlSha256'] === hash('sha256', $result['artifact']->html),
        'validated copy flows through editorial data into native rendered HTML');
    $check($evidence['privatePreviewOnly'] === true && $evidence['clientFinalAccepted'] === false &&
        $evidence['publicationAuthorized'] === false && $evidence['canPublish'] === false &&
        $evidence['canAcceptRealOrders'] === false, 'provider receipt grants no business authority');

    $db = new PDO('sqlite:'.$database);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $row = $db->query('SELECT * FROM onepage_provider_runs')->fetch(PDO::FETCH_ASSOC);
    $sendCount = static fn(): int => (int) $db->query('SELECT send_count FROM fixture_provider_calls WHERE id=1')->fetchColumn();
    $check($row['status'] === 'completed' && $row['receipt_json'] === $receipts[0] &&
        $row['task_sha256'] === $evidence['taskSha256'] && $sendCount() === 1,
        'actual Agents ledger durably contains the one completed attempt');
    $again = ProviderCopy::execute($manifestBytes, $source, 'Marca fictícia Sites', $model, $prepare, $worker);
    $check($prepareCalls === 2 && $workerCalls === 2 && count(array_unique($processIds)) === 2,
        'retry opens a new PHP process rather than reusing in-memory state');
    $check($receipts[1] === $receipts[0] && $again['taskJson'] === $result['taskJson'] &&
        $again['acceptedCopyJson'] === $result['acceptedCopyJson'] &&
        $again['artifact']->html === $result['artifact']->html && $sendCount() === 1,
        'new process replays persisted receipt without a second simulated send');
    $check((int) $db->query('SELECT count(*) FROM onepage_provider_runs')->fetchColumn() === 1,
        'repeat does not create another execution for the same task');

    $plan = json_decode($fixture('brief-render-plan.synthetic.json'), true, 16, JSON_THROW_ON_ERROR);
    $plan['snapshot']['manifestSha256'] = hash('sha256', $manifestBytes);
    $plan['renderInput']['sizeBytes'] = strlen($result['editorialJson']);
    $plan['renderInput']['sha256'] = hash('sha256', $result['editorialJson']);
    $plan['expectedArtifact'] = ['sha256' => $result['artifact']->digest, 'sizeBytes' => $result['artifact']->sizeBytes];
    $export = [
        'manifestBytes' => $manifestBytes, 'sourceBytes' => $source,
        'manifestSha256' => hash('sha256', $manifestBytes), 'payloadSha256' => hash('sha256', $source),
        'authorityVerified' => false, 'clientAccepted' => false, 'canPublish' => false, 'canAcceptRealOrders' => false,
    ];
    $handoff = OnepageReviewHandoffCandidate::build($export, $encode($plan), $result['editorialJson']);
    $review = json_decode($handoff['reviewBytes'], true, 16, JSON_THROW_ON_ERROR);
    $check($review['orderRef'] === $brief->orderRef && $review['briefRevision'] === $brief->briefRevision &&
        $review['artifactSha256'] === $evidence['htmlSha256'] && $review['canPublish'] === false &&
        $review['clientAccepted'] === false, 'existing review handoff retains the same order and exact artifact');

    withOnepageR04Loopback($result['artifact']->html,
        static function (Closure $http) use ($check, $result, $evidence): void {
            $ready = false;
            for ($attempt = 0; $attempt < 40; ++$attempt) {
                if ($http('/private-onepage', null)['status'] === 403) { $ready = true; break; }
                usleep(50000);
            }
            $check($ready, 'loopback fixture starts with unauthenticated access denied');
            $served = $http('/private-onepage', 'synthetic-buyer-one-session');
            $check($served['status'] === 200 && $served['noStore'] && $served['html'] &&
                $served['bytes'] === $result['artifact']->html &&
                hash('sha256', $served['bytes']) === $evidence['htmlSha256'],
                'independent HTTP read returns exact HTML generated from the validated receipt');
            $check($http('/private-onepage', 'synthetic-buyer-two-session')['status'] === 403,
                'another fixture session cannot read the generated preview');
        });

    $altered = $receipt; $altered['briefSha256'] = str_repeat('f', 64);
    $deny(static fn() => ProviderCopy::execute($manifestBytes, $source, 'Marca fictícia Sites', $model,
        $prepare, static fn(): string => $encode($altered)),
        'receipt from the real subprocess with an adulterated briefing binding is denied');
    $altered = $receipt; $altered['copy']['headline'] = '<script>fixture</script>';
    $altered['copySha256'] = hash('sha256', $encode($altered['copy']));
    $deny(static fn() => ProviderCopy::execute($manifestBytes, $source, 'Marca fictícia Sites', $model,
        $prepare, static fn(): string => $encode($altered)),
        'recalculated copy digest cannot make injected HTML acceptable');
    $check($sendCount() === 1, 'negative receipt checks never dispatch another provider attempt');
} finally {
    $db = null;
    foreach (glob($directory.'/*') ?: [] as $file) unlink($file);
    rmdir($directory);
}

echo 'ONEPAGE PROVIDER AGENTS INTEGRATION PASS: '.$checks.
    ' checks; real PHP subprocesses + SQLite + renderer + loopback HTTP; SIMULATED PROVIDER; NO API CALL.'."\n";
