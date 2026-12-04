<?php
declare(strict_types=1);

/**
 * Test-only subprocess: the real pinned Agents worker owns its SQLite ledger;
 * the transport callback returns a fictional response and never sends HTTP.
 * This fixture does not load the production CLI or its HTTP transport.
 */
ini_set('display_errors', '0');
ini_set('log_errors', '0');
if (PHP_SAPI !== 'cli' || getenv('SITES_ONEPAGE_PROVIDER_FIXTURE') !== '1') {
    fwrite(STDERR, "ONEPAGE_PROVIDER_FIXTURE_DENIED\n");
    exit(1);
}

try {
    $checkout = getenv('IMAGINE_AGENTS_CHECKOUT');
    $database = getenv('SITES_ONEPAGE_PROVIDER_FIXTURE_DB');
    if (!is_string($checkout) || !is_string($database) ||
        !str_starts_with($database, '/') || is_link($database) ||
        !is_file($database) || !is_readable($database) || !is_writable($database)) {
        throw new RuntimeException();
    }
    $agentRoot = realpath($checkout);
    $source = $agentRoot === false ? false : realpath(
        $agentRoot.'/src/Integration/OnepageResponsesProcessWorker.php',
    );
    if ($source === false || !str_starts_with($source, $agentRoot.'/')) {
        throw new RuntimeException();
    }
    require_once $source;
    $taskJson = stream_get_contents(STDIN, 2049);
    if (!is_string($taskJson) || $taskJson === '' || strlen($taskJson) > 2048) {
        throw new RuntimeException();
    }
    umask(0077);
    $db = new PDO('sqlite:'.$database);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE IF NOT EXISTS fixture_provider_calls (
        id INTEGER PRIMARY KEY CHECK (id=1), send_count INTEGER NOT NULL
    )');
    $db->exec('INSERT OR IGNORE INTO fixture_provider_calls (id, send_count) VALUES (1,0)');
    $worker = new \Imagine\Agents\Integration\OnepageResponsesProcessWorker($db);
    $receipt = $worker->execute($taskJson, 'model-fixture-only',
        static function (string $body, string $clientRequestId) use ($db): array {
            $request = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            if (($request['model'] ?? null) !== 'model-fixture-only' ||
                ($request['store'] ?? null) !== false ||
                ($request['max_output_tokens'] ?? null) !== 700 ||
                preg_match('/\Aonepage-[a-f0-9]{64}\z/D', $clientRequestId) !== 1) {
                throw new RuntimeException();
            }
            $db->exec('UPDATE fixture_provider_calls SET send_count=send_count+1 WHERE id=1');
            $copy = [
                'schemaVersion' => 'sites.ai-copy.v1',
                'headline' => 'Cuidado fictício para sua bicicleta',
                'description' => 'Exemplo de revisão e manutenção, sem atendimento ou comércio real.',
                'callToAction' => 'Conheça a demonstração',
                'benefits' => ['Revisão demonstrativa', 'Orientação fictícia'],
            ];
            $response = [
                'id' => 'resp_fixture_onepage_001',
                'object' => 'response',
                'model' => 'model-fixture-only',
                'status' => 'completed',
                'error' => null,
                'incomplete_details' => null,
                'tools' => [],
                'output' => [
                    ['type' => 'reasoning', 'id' => 'rs_fixture_reasoning_001', 'summary' => []],
                    [
                        'type' => 'message', 'role' => 'assistant', 'status' => 'completed',
                        'content' => [[
                            'type' => 'output_text',
                            // Exercise normalization of ordinary provider JSON bytes.
                            'text' => json_encode($copy, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT),
                            'annotations' => [], 'logprobs' => [],
                        ]],
                    ],
                ],
                'usage' => ['input_tokens' => 112, 'output_tokens' => 84, 'total_tokens' => 196],
            ];
            return [
                'status' => 200,
                'body' => json_encode($response, JSON_THROW_ON_ERROR),
                'requestId' => 'req_fixture_onepage_001',
            ];
        });
    if (strlen($receipt) > 8192 || fwrite(STDOUT, $receipt) !== strlen($receipt)) {
        throw new RuntimeException();
    }
} catch (Throwable) {
    fwrite(STDERR, "ONEPAGE_PROVIDER_FIXTURE_DENIED\n");
    exit(1);
}
