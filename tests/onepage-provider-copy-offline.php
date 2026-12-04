<?php
declare(strict_types=1);

/** Pure consumer boundary tests. Every callback and provider body is fictional. */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Imagine\\Sites\\Production\\';
    if (!str_starts_with($class, $prefix)) return;
    $name = substr($class, strlen($prefix));
    if (preg_match('/\A[A-Za-z][A-Za-z0-9]*\z/D', $name) !== 1) throw new RuntimeException();
    require_once __DIR__.'/../src/Production/'.$name.'.php';
});

use Imagine\Sites\Production\BriefSnapshotInput;
use Imagine\Sites\Production\InertPreviewAudit;
use Imagine\Sites\Production\LocalSiteRendering;
use Imagine\Sites\Production\OnepageAgentTaskCandidate as Task;
use Imagine\Sites\Production\OnepageProviderCopyCandidate as Consumer;

$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) throw new RuntimeException('FAIL '.$label);
    ++$checks;
};
$encode = static fn(mixed $value): string => json_encode($value,
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$denied = static function (callable $action): bool {
    $denied = false;
    ob_start();
    try { $action(); } catch (RuntimeException $error) {
        $denied = $error->getMessage() === 'ONEPAGE_PROVIDER_COPY_DENIED' && $error->getPrevious() === null;
    } finally {
        $output = ob_get_clean();
    }
    return $denied && $output === '';
};
$directory = __DIR__.'/../contracts/portal-sites/candidates/brief-production-v1/examples/';
$source = file_get_contents($directory.'onepage-brief.synthetic.json');
$manifest = json_decode(file_get_contents($directory.'brief-snapshot.synthetic.json'), true, 16, JSON_THROW_ON_ERROR);
$manifest['payload']['sha256'] = hash('sha256', $source);
$manifest['payload']['sizeBytes'] = strlen($source);
$manifestBytes = $encode($manifest);
$brief = BriefSnapshotInput::fromJson($manifestBytes, $source);
$brand = 'Marca & Oficina Fictícia';
$model = 'model-offline-only';
$copy = [
    'schemaVersion' => 'sites.ai-copy.v1',
    'headline' => 'Cuidado fictício para sua bicicleta',
    'description' => 'Uma oficina demonstrativa com revisão & atenção aos detalhes.',
    'callToAction' => 'Conheça o exemplo',
    'benefits' => ['Revisão demonstrativa', 'Atendimento fictício'],
];

// This independent fixture is the trusted host's preparation port. The
// separate cross-repository test supplies the actual pinned Agents boundary.
$prepare = static function (string $taskJson, string $explicitModel) use ($encode): string {
    return $encode([
        'model' => $explicitModel, 'store' => false, 'stream' => false, 'max_output_tokens' => 700,
        'input' => [['role' => 'user', 'content' => [[
            'type' => 'input_text', 'text' => 'Conteúdo inteiramente fictício para teste offline.',
        ]]]],
        'text' => ['format' => [
            'type' => 'json_schema', 'name' => 'imagine_sites_ai_copy_v1', 'strict' => true,
            'schema' => [
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'schemaVersion' => ['type' => 'string', 'enum' => ['sites.ai-copy.v1']],
                    'headline' => ['type' => 'string'], 'description' => ['type' => 'string'],
                    'callToAction' => ['type' => 'string'],
                    'benefits' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['schemaVersion', 'headline', 'description', 'callToAction', 'benefits'],
            ],
        ]],
    ]);
};
$receiptFor = static function (string $taskJson, string $explicitModel) use ($encode, $prepare, $copy): string {
    $task = json_decode($taskJson, true, 8, JSON_THROW_ON_ERROR);
    $taskHash = hash('sha256', $taskJson);
    $requestHash = hash('sha256', $prepare($taskJson, $explicitModel));
    return $encode([
        'schemaVersion' => 'sites.onepage-provider-response.v1',
        'workerVersion' => 'imagine.onepage-responses-worker.v1',
        'executionMode' => 'provider-response',
        'taskRef' => $task['taskRef'], 'correlationRef' => $task['correlationRef'],
        'taskAgentVersion' => $task['agentVersion'], 'taskSha256' => $taskHash,
        'briefRevision' => $task['briefRevision'], 'briefSha256' => $task['briefSha256'],
        'copy' => $copy, 'copySha256' => hash('sha256', $encode($copy)),
        'provider' => [
            'name' => 'openai-responses', 'model' => $explicitModel,
            'responseRef' => 'resp_offline_only_001', 'requestId' => 'req_offline_only',
            'clientRequestId' => 'onepage-'.hash('sha256', 'imagine.onepage-responses-worker.v1'."\n".
                $task['taskRef']."\n".$taskHash."\n".$explicitModel."\n".$requestHash),
            'requestSha256' => $requestHash, 'inputTokens' => 112, 'outputTokens' => 84,
        ],
    ]);
};
$run = static fn(?Closure $preparer, ?Closure $worker): array => Consumer::execute(
    $manifestBytes, $source, $brand, $model, $preparer, $worker,
);

$prepareCalls = 0; $workerCalls = 0; $preparedTask = null; $workedTask = null;
ob_start();
$result = $run(
    static function (string $taskJson, string $explicitModel) use ($prepare, &$prepareCalls, &$preparedTask): string {
        ++$prepareCalls; $preparedTask = $taskJson;
        echo 'synthetic preparation diagnostic';
        return $prepare($taskJson, $explicitModel);
    },
    static function (string $taskJson, string $explicitModel) use ($receiptFor, &$workerCalls, &$workedTask): string {
        ++$workerCalls; $workedTask = $taskJson;
        echo 'synthetic worker diagnostic';
        return $receiptFor($taskJson, $explicitModel);
    },
);
$output = ob_get_clean();
$taskJson = $result['taskJson'];
$task = json_decode($taskJson, true, 8, JSON_THROW_ON_ERROR);
$check($prepareCalls === 1 && $workerCalls === 1 && $preparedTask === $workedTask &&
    $preparedTask === $taskJson && $output === '', 'one call per trusted port and no diagnostic output');
$check(array_keys($result) === ['taskJson', 'acceptedCopyJson', 'editorialJson', 'artifact', 'evidence'],
    'bounded consumer return contract');
// Golden serialization of the unchanged Sites #579 task for committed source
// and compact fixture manifest, independently calculated from its binding.
$check(hash('sha256', $taskJson) === '402007884dd142cc8afa386a8a96cb7bf973f8a6c878a74d16a85dd2302e3da5',
    'task bytes preserve historical Sites 579 protocol');
$check(Task::fromBrief($brief) === $taskJson && $task['agentVersion'] === 'imagine.onepage-agent.mock.v1',
    'reusable task factory preserves task protocol version');
$check(!str_contains($taskJson, $brief->tenantRef) && !str_contains($taskJson, $brief->orderRef) &&
    !str_contains($taskJson, $brief->siteRef) && !str_contains($taskJson, $brand) &&
    !str_contains($taskJson, 'company_name') && strlen($taskJson) <= 2048,
    'rich source and selectors are not copied to task payload');
$check($result['acceptedCopyJson'] === $encode($copy) &&
    $result['evidence']['acceptedCopySha256'] === hash('sha256', $encode($copy)),
    'accepted copy has canonical verified bytes');
$editorial = json_decode($result['editorialJson'], true, 8, JSON_THROW_ON_ERROR);
$check($editorial['productCode'] === 'onepage' && $editorial['brand'] === $brand && count($editorial) === 6,
    'editorial product and official brand remain independently selected');
$rendered = LocalSiteRendering::render($result['editorialJson']);
$check($rendered->html === $result['artifact']->html && $rendered->digest === $result['artifact']->digest &&
    InertPreviewAudit::isSafe($rendered->html) && str_contains($rendered->html, 'Marca &amp; Oficina Fictícia'),
    'existing renderer receives inert exact editorial content');
$evidence = $result['evidence'];
$check($evidence['executionMode'] === 'validated-provider-receipt' && $evidence['privatePreviewOnly'] === true &&
    $evidence['clientFinalAccepted'] === false && $evidence['publicationAuthorized'] === false &&
    $evidence['canPublish'] === false && $evidence['canAcceptRealOrders'] === false,
    'validation makes no claim of live execution, acceptance or publication');
$check($evidence['tenantRef'] === $brief->tenantRef && $evidence['orderRef'] === $brief->orderRef &&
    $evidence['siteRef'] === $brief->siteRef && $evidence['sourceVersion'] === $brief->sourceVersion &&
    $evidence['manifestSha256'] === hash('sha256', $manifestBytes) &&
    $evidence['providerReceiptSha256'] === hash('sha256', $receiptFor($taskJson, $model)) &&
    $evidence['editorialSha256'] === hash('sha256', $result['editorialJson']) &&
    $evidence['htmlSha256'] === hash('sha256', $rendered->html), 'evidence binds original source to rendered bytes');

foreach ([
    'tenantRef' => 'another-fictional-tenant', 'orderRef' => 'another-fictional-order',
    'siteRef' => '33333333-3333-4333-8333-333333333333', 'contractRevision' => 2,
    'snapshotRef' => '44444444-4444-4444-8444-444444444444', 'sourceVersion' => 13,
] as $field => $replacement) {
    $changed = $manifest; $changed[$field] = $replacement;
    $changedTask = json_decode(Task::fromBrief(BriefSnapshotInput::fromJson($encode($changed), $source)), true, 8, JSON_THROW_ON_ERROR);
    $check($changedTask['taskRef'] !== $task['taskRef'] && $changedTask['correlationRef'] !== $task['correlationRef'],
        'task binds independent '.$field);
}
$prettyManifest = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$check(Task::fromBrief(BriefSnapshotInput::fromJson($prettyManifest, $source)) !== $taskJson,
    'manifest byte digest remains part of task identity');

$preflightCalls = 0;
$neverWorker = static function () use (&$preflightCalls): string { ++$preflightCalls; return ''; };
$check($denied(fn() => $run(null, $neverWorker)) && $preflightCalls === 0, 'missing preparer denied before worker');
$check($denied(fn() => $run($prepare, null)), 'missing worker denied');
foreach (['', 'MODEL', 'model with spaces', str_repeat('m', 65)] as $invalidModel) {
    $check($denied(fn() => Consumer::execute($manifestBytes, $source, $brand, $invalidModel, $prepare, $neverWorker)) &&
        $preflightCalls === 0, 'invalid explicit model denied before worker');
}
foreach (['', str_repeat('b', 121), "\u{00A0}\u{2003}"] as $invalidBrand) {
    $check($denied(fn() => Consumer::execute($manifestBytes, $source, $invalidBrand, $model, $prepare, $neverWorker)) &&
        $preflightCalls === 0, 'invalid independently supplied brand denied before worker');
}
$check($denied(fn() => Consumer::execute($manifestBytes, $source.' ', $brand, $model, $prepare, $neverWorker)) &&
    $preflightCalls === 0, 'altered source bytes denied before worker');
$unapproved = $manifest; $unapproved['sourceState'] = 'draft';
$check($denied(fn() => Consumer::execute($encode($unapproved), $source, $brand, $model, $prepare, $neverWorker)) &&
    $preflightCalls === 0, 'unapproved source state denied before worker');

$denyRequest = static function (string $label, Closure $modify) use ($run, $prepare, $denied, $check): void {
    $preparations = 0; $workers = 0;
    $bad = static function (string $taskJson, string $model) use ($prepare, $modify, &$preparations): mixed {
        ++$preparations;
        return $modify($prepare($taskJson, $model));
    };
    $worker = static function () use (&$workers): string { ++$workers; return ''; };
    $check($denied(fn() => $run($bad, $worker)) && $preparations === 1 && $workers === 0, $label);
};
$requestMutation = static function (Closure $mutate) use ($encode): Closure {
    return static function (string $json) use ($mutate, $encode): string {
        $value = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $mutate($value);
        return $encode($value);
    };
};
foreach ([
    'tools in request' => static function (array &$r): void { $r['tools'] = []; },
    'wrong requested model' => static function (array &$r): void { $r['model'] = 'other-model'; },
    'enabled storage' => static function (array &$r): void { $r['store'] = true; },
    'streaming request' => static function (array &$r): void { $r['stream'] = true; },
    'over-budget requested tokens' => static function (array &$r): void { $r['max_output_tokens'] = 701; },
    'wrong role' => static function (array &$r): void { $r['input'][0]['role'] = 'developer'; },
    'multiple messages' => static function (array &$r): void { $r['input'][] = $r['input'][0]; },
    'image input' => static function (array &$r): void { $r['input'][0]['content'][0]['type'] = 'input_image'; },
    'non-strict copy schema' => static function (array &$r): void { $r['text']['format']['strict'] = false; },
    'open copy schema' => static function (array &$r): void { $r['text']['format']['schema']['additionalProperties'] = true; },
    'wrong copy version' => static function (array &$r): void { $r['text']['format']['schema']['properties']['schemaVersion']['enum'] = ['sites.ai-copy.v4']; },
] as $label => $mutate) $denyRequest($label.' denied before worker', $requestMutation($mutate));
$denyRequest('request duplicate key denied', static fn(string $json): string => '{"store":false,'.substr($json, 1));
$denyRequest('request nested duplicate key denied', static fn(string $json): string => str_replace('"strict":true', '"strict":true,"stric\u0074":true', $json));
$denyRequest('oversized request denied', static fn(): string => str_repeat(' ', 4097));
$denyRequest('non-string request denied', static fn(): array => []);
$denyRequest('preparer exception is masked without worker', static function (): never { echo 'fixture'; throw new RuntimeException('fixture-only diagnostic'); });

$denyReceipt = static function (string $label, Closure $modify) use ($run, $prepare, $receiptFor, $denied, $check): void {
    $calls = 0;
    $worker = static function (string $taskJson, string $model) use ($receiptFor, $modify, &$calls): mixed {
        ++$calls;
        return $modify($receiptFor($taskJson, $model));
    };
    $check($denied(fn() => $run($prepare, $worker)) && $calls === 1, $label);
};
foreach ([
    'schemaVersion' => 'sites.onepage-agent-response.v1', 'workerVersion' => 'imagine.other-worker.v1',
    'executionMode' => 'simulated', 'taskRef' => 'task-other', 'correlationRef' => 'corr-other',
    'taskAgentVersion' => 'imagine.other-agent.v1', 'taskSha256' => str_repeat('0', 64),
    'briefRevision' => 2, 'briefSha256' => str_repeat('0', 64), 'copySha256' => str_repeat('0', 64),
] as $field => $replacement) {
    $denyReceipt('wrong receipt '.$field, $requestMutation(static function (array &$r) use ($field, $replacement): void { $r[$field] = $replacement; }));
}
foreach ([
    'name' => 'other-provider', 'model' => 'other-model', 'responseRef' => 'not-a-response',
    'requestId' => "req_bad\nheader", 'clientRequestId' => 'onepage-wrong',
    'requestSha256' => str_repeat('0', 64), 'inputTokens' => 1000001, 'outputTokens' => 701,
] as $field => $replacement) {
    $denyReceipt('wrong provider '.$field, $requestMutation(static function (array &$r) use ($field, $replacement): void { $r['provider'][$field] = $replacement; }));
}
$denyReceipt('worker cannot select a different hash and recompute its own trace', $requestMutation(static function (array &$r) use ($model): void {
    $r['provider']['requestSha256'] = str_repeat('a', 64);
    $r['provider']['clientRequestId'] = 'onepage-'.hash('sha256', 'imagine.onepage-responses-worker.v1'."\n".
        $r['taskRef']."\n".$r['taskSha256']."\n".$model."\n".$r['provider']['requestSha256']);
}));
foreach (['outputTokens' => '84', 'inputTokens' => -1] as $field => $replacement) {
    $denyReceipt('strict token integer '.$field, $requestMutation(static function (array &$r) use ($field, $replacement): void { $r['provider'][$field] = $replacement; }));
}
foreach ([
    'top-level authority' => static function (array &$r): void { $r['canPublish'] = true; },
    'provider authority' => static function (array &$r): void { $r['provider']['authenticated'] = true; },
    'missing provider metadata' => static function (array &$r): void { unset($r['provider']['requestId']); },
    'string brief revision' => static function (array &$r): void { $r['briefRevision'] = '1'; },
] as $label => $mutate) $denyReceipt($label.' denied', $requestMutation($mutate));

$copyMutation = static function (Closure $mutate) use ($requestMutation, $encode): Closure {
    return $requestMutation(static function (array &$r) use ($mutate, $encode): void {
        $mutate($r['copy']);
        $r['copySha256'] = hash('sha256', $encode($r['copy']));
    });
};
foreach ([
    'historical copy v4' => static function (array &$c): void { $c['schemaVersion'] = 'sites.ai-copy.v4'; },
    'model-selected brand' => static function (array &$c): void { $c['brand'] = 'Substituição'; },
    'HTML despite recomputed hash' => static function (array &$c): void { $c['headline'] = '<script>alert(1)</script>'; },
    'external URL' => static function (array &$c): void { $c['description'] = 'Veja https://invalid.example'; },
    'script URL' => static function (array &$c): void { $c['benefits'][0] = 'javascript:fixture'; },
    'bidi controls' => static function (array &$c): void { $c['headline'] = "Oficina\u{202E}oculta"; },
    'Unicode blank' => static function (array &$c): void { $c['headline'] = "\u{00A0}\u{2003}"; },
    'CTA beyond Sites limit' => static function (array &$c): void { $c['callToAction'] = str_repeat('á', 81); },
    'description beyond provider limit' => static function (array &$c): void { $c['description'] = str_repeat('d', 481); },
    'excess benefits' => static function (array &$c): void { $c['benefits'] = array_fill(0, 5, 'Exemplo'); },
    'benefit beyond provider limit' => static function (array &$c): void { $c['benefits'] = [str_repeat('b', 151)]; },
    'benefit dictionary' => static function (array &$c): void { $c['benefits'] = ['named' => 'Exemplo']; },
    'empty benefits' => static function (array &$c): void { $c['benefits'] = []; },
] as $label => $mutate) $denyReceipt($label.' denied', $copyMutation($mutate));
$denyReceipt('duplicate top-level decoded key denied', static fn(string $json): string => '{"schemaVersio\u006e":"sites.onepage-provider-response.v1",'.substr($json, 1));
$denyReceipt('duplicate provider key denied', static fn(string $json): string => str_replace('"outputTokens":84', '"outputTokens":84,"outputToken\u0073":84', $json));
$denyReceipt('duplicate copy key denied', static fn(string $json): string => str_replace('"copy":{', '"copy":{"schemaVersion":"sites.ai-copy.v1",', $json));
$denyReceipt('fractional JSON token syntax denied', static fn(string $json): string => str_replace('"outputTokens":84', '"outputTokens":84.0', $json));
$denyReceipt('non-string worker result denied', static fn(): array => []);
$denyReceipt('oversized receipt denied', static fn(): string => str_repeat(' ', 8193));
$denyReceipt('invalid UTF-8 receipt denied', static fn(): string => "{\"copy\":\"\xC3\x28\"}");
$denyReceipt('trailing JSON document denied', static fn(string $json): string => $json.'{}');
$denyReceipt('worker exception is masked without retry', static function (): never { echo 'fixture'; throw new RuntimeException('fixture-only diagnostic'); });

$otherManifest = $manifest; $otherManifest['orderRef'] = 'other-fictional-order';
$otherTask = Task::fromBrief(BriefSnapshotInput::fromJson($encode($otherManifest), $source));
$denyReceipt('valid receipt from another order denied', static fn(): string => $receiptFor($otherTask, $model));
$check($denied(fn() => $run(static fn(string $t, string $m): string => ' '.$prepare($t, $m), $receiptFor)),
    'request digest is based on exact prepared bytes');

$formatWorker = static function (string $taskJson, string $explicitModel) use ($receiptFor): string {
    $receipt = json_decode($receiptFor($taskJson, $explicitModel), true, 16, JSON_THROW_ON_ERROR);
    $receipt['copy'] = array_reverse($receipt['copy'], true);
    $receipt['provider']['requestId'] = null;
    $receipt['provider']['inputTokens'] = 0;
    $receipt['provider']['outputTokens'] = 700;
    return json_encode($receipt, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
};
$formatted = $run($prepare, $formatWorker);
$check($formatted['acceptedCopyJson'] === $result['acceptedCopyJson'] &&
    $formatted['artifact']->html === $result['artifact']->html && $formatted['evidence']['outputTokens'] === 700,
    'whitespace, key order and escaped Unicode normalize only accepted copy with exact 700-token boundary');

echo $checks." OnePage provider consumer offline checks passed. Fictional callbacks only; no API, credential, approval or publication.\n";
