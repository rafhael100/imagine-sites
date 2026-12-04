<?php
declare(strict_types=1);

/**
 * Focused process-adapter checks. Six small fictional child programs and the
 * real pinned Agents CLI in its disabled mode. No provider/API execution.
 * Linux CI uses /proc to verify that the timed-out child was also reaped.
 */
require_once dirname(__DIR__).'/src/Production/OnepageProviderProcessCandidate.php';

use Imagine\Sites\Production\OnepageProviderProcessCandidate as Process;

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException('OnePage provider process: '.$message);
    ++$checks;
};
$deny = static function (callable $call, string $expected, string $message) use ($check): void {
    $denied = false;
    ob_start();
    try { $call(); } catch (RuntimeException $error) {
        $denied = $error->getMessage() === $expected && $error->getPrevious() === null;
    } finally {
        $output = ob_get_clean();
    }
    $check($denied && $output === '', $message);
};
$configuredPhp = getenv('SITES_ONEPAGE_TRUSTED_PHP_EXECUTABLE');
$php = is_string($configuredPhp) && $configuredPhp !== '' ? $configuredPhp : PHP_BINARY;
$checkout = getenv('IMAGINE_AGENTS_CHECKOUT');
$agentRoot = is_string($checkout) ? realpath($checkout) : false;
if ($agentRoot === false || !is_file($agentRoot.'/tools/onepage_responses_process_worker.php')) {
    throw new RuntimeException('Pinned AI Agents checkout is required through IMAGINE_AGENTS_CHECKOUT');
}
$temporary = sys_get_temp_dir().'/sites-provider-process-'.bin2hex(random_bytes(10));
if (!mkdir($temporary, 0700) || !mkdir($temporary.'/tools', 0700)) {
    throw new RuntimeException('Could not prepare fictional child process');
}
$script = $temporary.'/tools/onepage_responses_process_worker.php';
$write = static function (string $program) use ($script): void {
    $bytes = "<?php\ndeclare(strict_types=1);\n".$program."\n";
    if (file_put_contents($script, $bytes, LOCK_EX) !== strlen($bytes)) {
        throw new RuntimeException('Could not prepare bounded process fixture');
    }
};
$model = 'model-fixture-only';
$environment = [
    'IMAGINE_ONEPAGE_PROVIDER_ENABLED' => '0',
    'IMAGINE_ONEPAGE_PROVIDER_MODEL' => $model,
    'IMAGINE_ONEPAGE_PROVIDER_DB' => '',
    'IMAGINE_ONEPAGE_PROVIDER_API_KEY' => '',
];
$error = 'ONEPAGE_PROVIDER_PROCESS_DENIED';
$reconcile = 'ONEPAGE_PROVIDER_RECONCILIATION_REQUIRED';
$run = static fn(?array $env = null, int $deadline = 2500): string =>
    Process::run('{}', $model, $temporary, $php, $env ?? $environment, $deadline);
$savedEnvironment = [];

try {
    $write('file_put_contents(__DIR__."/launch.marker", "1"); echo "{}";');
    // Cheap preflights must never start even this inert process.
    $ignoreArgs = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');
    $taskCanary = 'ONEPAGE_NONSECRET_TASK_TRACE_CANARY';
    $keyCanary = 'ONEPAGE_NONSECRET_KEY_TRACE_CANARY';
    $privateEnvironment = $environment;
    $privateEnvironment['IMAGINE_ONEPAGE_PROVIDER_ENABLED'] = '1';
    $privateEnvironment['IMAGINE_ONEPAGE_PROVIDER_DB'] = $temporary.'/tools/fixture.sqlite';
    $privateEnvironment['IMAGINE_ONEPAGE_PROVIDER_API_KEY'] = $keyCanary;
    $rejected = false; $sensitive = false;
    ob_start();
    try {
        Process::run($taskCanary.str_repeat('x', 2049), $model, $temporary, $php, $privateEnvironment);
    } catch (RuntimeException $caught) {
        $arguments = $caught->getTrace()[0]['args'] ?? [];
        $rejected = $caught->getMessage() === $error && $caught->getPrevious() === null;
        $sensitive = ($arguments[0] ?? null) instanceof SensitiveParameterValue &&
            ($arguments[4] ?? null) instanceof SensitiveParameterValue &&
            !str_contains($caught->getTraceAsString(), $taskCanary) &&
            !str_contains($caught->getTraceAsString(), $keyCanary);
    } finally {
        $traceOutput = ob_get_clean();
        if ($ignoreArgs !== false) ini_set('zend.exception_ignore_args', $ignoreArgs);
    }
    $check($rejected && $traceOutput === '', 'oversized task rejected before process creation');
    $check($sensitive, 'task and explicit environment are redacted even when exception arguments are enabled');
    $deny(static fn() => Process::run('', $model, $temporary, $php, $environment),
        $error, 'empty task rejected before process creation');
    $deny(static fn() => Process::run('{}', 'other-fixture-model', $temporary, $php, $environment),
        $error, 'environment cannot silently select another model');
    $extra = $environment; $extra['PHPRC'] = '/synthetic-unapproved-config';
    $deny(static fn() => $run($extra), $error, 'configuration rejects an unapproved environment key');
    $missing = $environment; unset($missing['IMAGINE_ONEPAGE_PROVIDER_API_KEY']);
    $deny(static fn() => $run($missing), $error, 'configuration requires all four explicit fields');
    $deny(static fn() => $run(null, 49), $error, 'deadline below the bounded range is rejected');
    $deny(static fn() => $run(null, 60001), $error, 'deadline above the bounded range is rejected');
    $deny(static fn() => Process::run('{}', $model, $temporary.'/absent', $php, $environment),
        $error, 'missing trusted checkout rejected');
    $deny(static fn() => Process::run('{}', $model, $temporary, 'php', $environment),
        $error, 'relative PHP executable rejected');
    $check(!is_file($temporary.'/tools/launch.marker'), 'all invalid configurations remained before launch');

    // Only this locally generated stub is enabled, with an inert fake credential.
    // The actual Agents CLI below is always disabled and receives no credential.
    $write(<<<'PHP'
$blocked = [
    'ONEPAGE_PARENT_CANARY', 'OPENAI_API_KEY', 'PHPRC',
    'PHP_INI_SCAN_DIR', 'LD_PRELOAD', 'LD_LIBRARY_PATH',
];
$inherited = false;
foreach ($blocked as $name) {
    $value = getenv($name);
    if (is_string($value) && str_contains($value, 'ONEPAGE_NONSECRET_PARENT_CANARY')) $inherited = true;
}
$expected = [
    'IMAGINE_ONEPAGE_PROVIDER_ENABLED' => '1',
    'IMAGINE_ONEPAGE_PROVIDER_MODEL' => 'model-fixture-only',
    'IMAGINE_ONEPAGE_PROVIDER_DB' => __DIR__.'/fixture.sqlite',
    'IMAGINE_ONEPAGE_PROVIDER_API_KEY' => 'fixture-not-a-real-provider-key',
];
$exact = true;
foreach ($expected as $name => $value) if (getenv($name) !== $value) $exact = false;
echo json_encode(['allowed' => $exact, 'parentInherited' => $inherited], JSON_THROW_ON_ERROR);
PHP);
    foreach (['ONEPAGE_PARENT_CANARY', 'OPENAI_API_KEY', 'PHPRC', 'PHP_INI_SCAN_DIR',
        'LD_PRELOAD', 'LD_LIBRARY_PATH', 'IMAGINE_ONEPAGE_PROVIDER_MODEL'] as $name) {
        $savedEnvironment[$name] = getenv($name);
        putenv($name.'=ONEPAGE_NONSECRET_PARENT_CANARY');
    }
    $explicit = $environment;
    $explicit['IMAGINE_ONEPAGE_PROVIDER_ENABLED'] = '1';
    $explicit['IMAGINE_ONEPAGE_PROVIDER_DB'] = $temporary.'/tools/fixture.sqlite';
    $explicit['IMAGINE_ONEPAGE_PROVIDER_API_KEY'] = 'fixture-not-a-real-provider-key';
    try {
        $check($run($explicit) === '{"allowed":true,"parentInherited":false}',
            'only trusted explicit configuration crosses the environment boundary');
    } finally {
        foreach ($savedEnvironment as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        $savedEnvironment = [];
    }

    $write(<<<'PHP'
file_put_contents(__DIR__.'/timeout.pid', (string) getmypid(), LOCK_EX);
usleep(2500000);
echo '{}';
PHP);
    $started = hrtime(true);
    $deny(static fn() => $run(null, 250), $error, 'stalled process fails at the adapter deadline');
    $check(hrtime(true) - $started < 2000000000, 'timeout cleanup does not wait for the stalled child');
    $pidBytes = file_get_contents($temporary.'/tools/timeout.pid');
    $check(is_string($pidBytes) && preg_match('/\A[1-9][0-9]*\z/D', $pidBytes) === 1,
        'timeout fixture actually began executing');
    clearstatcache();
    $check(!is_dir('/proc/'.$pidBytes), 'timed-out child is terminated and reaped before return');

    $write('echo str_repeat("X", 8193);');
    $deny(static fn() => $run(), $error, 'stdout over 8192 bytes is rejected without a partial result');
    $write('fwrite(STDERR, "PRIVATE_SYNTHETIC_DIAGNOSTIC".str_repeat("X", 257)); echo "{}";');
    $deny(static fn() => $run(), $error, 'oversized stderr never leaks through the public exception or stdout');

    $write(<<<'PHP'
$marker = __DIR__.'/reconciliation-attempts';
$count = is_file($marker) ? (int) file_get_contents($marker) : 0;
file_put_contents($marker, (string) ($count + 1), LOCK_EX);
fwrite(STDERR, "ONEPAGE_PROVIDER_RECONCILIATION_REQUIRED\n");
exit(2);
PHP);
    $deny(static fn() => $run(), $reconcile, 'exact reconciliation status is preserved');
    $check(file_get_contents($temporary.'/tools/reconciliation-attempts') === '1',
        'reconciliation does not trigger a second process attempt');
    $write('fwrite(STDERR, "ONEPAGE_PROVIDER_RECONCILIATION_REQUIRED\n"); exit(1);');
    $deny(static fn() => $run(), $error, 'canonical text with the wrong exit code is not trusted');

    $ledger = $temporary.'/disabled.sqlite';
    if (!touch($ledger) || !chmod($ledger, 0600)) throw new RuntimeException('Cannot prepare disabled marker');
    $disabled = $environment;
    $disabled['IMAGINE_ONEPAGE_PROVIDER_DB'] = $ledger;
    $deny(static fn() => Process::run('{}', $model, $agentRoot, $php, $disabled, 2500),
        'ONEPAGE_PROVIDER_DISABLED', 'real pinned Agents CLI remains disabled through the production adapter');
    clearstatcache(true, $ledger);
    $check(filesize($ledger) === 0, 'disabled real CLI never initializes or claims the ledger');
} finally {
    foreach ($savedEnvironment as $name => $value) putenv($value === false ? $name : $name.'='.$value);
    foreach (glob($temporary.'/tools/*') ?: [] as $file) unlink($file);
    rmdir($temporary.'/tools');
    foreach (glob($temporary.'/*') ?: [] as $file) unlink($file);
    rmdir($temporary);
}

echo 'ONEPAGE PROVIDER PROCESS PASS: '.$checks.
    ' checks; bounded PHP subprocesses; real CLI disabled; NO API CALL.'."\n";
