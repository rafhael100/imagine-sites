<?php
declare(strict_types=1);

namespace Imagine\Sites\Production;

use RuntimeException;
use Throwable;

/**
 * Bounded local port to the separately provisioned Agents provider executable.
 * Paths, model, enablement and credential belong to the trusted service host;
 * none is a customer/task setting or proof of admission or publication rights.
 * An explicit PHP wrapper must exec the runtime without background children:
 * this supervisor owns the direct process, not an arbitrary process tree.
 */
final class OnepageProviderProcessCandidate
{
    private const DENIED = 'ONEPAGE_PROVIDER_PROCESS_DENIED';
    private const DISABLED = 'ONEPAGE_PROVIDER_DISABLED';
    private const RECONCILE = 'ONEPAGE_PROVIDER_RECONCILIATION_REQUIRED';
    private const NOT_FOUND = 'ONEPAGE_PROVIDER_RESULT_NOT_FOUND';
    private const SCRIPT = 'onepage_responses_process_worker.php';
    private const READ_SCRIPT = 'onepage_responses_read_result.php';
    private const ENV_KEYS = [
        'IMAGINE_ONEPAGE_PROVIDER_ENABLED', 'IMAGINE_ONEPAGE_PROVIDER_MODEL',
        'IMAGINE_ONEPAGE_PROVIDER_DB', 'IMAGINE_ONEPAGE_PROVIDER_API_KEY',
    ];
    private const READ_ENV_KEYS = ['IMAGINE_ONEPAGE_PROVIDER_MODEL', 'IMAGINE_ONEPAGE_PROVIDER_DB'];

    public static function run(
        #[\SensitiveParameter] string $taskJson,
        string $expectedModel,
        string $trustedCheckoutRoot,
        string $phpExecutable,
        #[\SensitiveParameter] array $trustedWorkerEnvironment,
        int $deadlineMs = 45000,
    ): string {
        try {
            self::environment($trustedWorkerEnvironment, self::ENV_KEYS);
            $enabled = $trustedWorkerEnvironment['IMAGINE_ONEPAGE_PROVIDER_ENABLED'];
            $model = $trustedWorkerEnvironment['IMAGINE_ONEPAGE_PROVIDER_MODEL'];
            $database = $trustedWorkerEnvironment['IMAGINE_ONEPAGE_PROVIDER_DB'];
            $credential = $trustedWorkerEnvironment['IMAGINE_ONEPAGE_PROVIDER_API_KEY'];
            if (!in_array($enabled, ['0', '1'], true) || $model !== $expectedModel ||
                (($enabled === '1' || $credential !== '') &&
                    preg_match('/\A[\x21-\x7E]{1,1024}\z/D', $credential) !== 1) ||
                (($enabled === '1' || $database !== '') && !str_starts_with($database, '/'))) {
                throw new RuntimeException();
            }
        } catch (Throwable) {
            throw new RuntimeException(self::DENIED);
        }
        return self::supervise($taskJson, $expectedModel, $trustedCheckoutRoot, $phpExecutable,
            $trustedWorkerEnvironment, self::SCRIPT, [],
            [1 => self::DISABLED, 2 => self::RECONCILE], $deadlineMs);
    }

    /**
     * Read an already-persisted receipt with no credential or enablement flag.
     * Missing or indeterminate results never fall back to the execution port.
     */
    public static function recover(
        #[\SensitiveParameter] string $taskJson,
        string $expectedModel,
        string $trustedCheckoutRoot,
        string $phpExecutable,
        #[\SensitiveParameter] array $trustedReadEnvironment,
        int $deadlineMs = 5000,
    ): string {
        try {
            self::environment($trustedReadEnvironment, self::READ_ENV_KEYS);
            if ($trustedReadEnvironment['IMAGINE_ONEPAGE_PROVIDER_MODEL'] !== $expectedModel ||
                !str_starts_with($trustedReadEnvironment['IMAGINE_ONEPAGE_PROVIDER_DB'], '/')) {
                throw new RuntimeException();
            }
        } catch (Throwable) {
            throw new RuntimeException(self::DENIED);
        }
        return self::supervise($taskJson, $expectedModel, $trustedCheckoutRoot, $phpExecutable,
            $trustedReadEnvironment, self::READ_SCRIPT, ['receipt'],
            [2 => self::RECONCILE, 3 => self::NOT_FOUND], $deadlineMs);
    }

    /** @param list<string> $keys */
    private static function environment(#[\SensitiveParameter] array $environment, array $keys): void
    {
        if (count($environment) !== count($keys) || array_diff($keys, array_keys($environment))) {
            throw new RuntimeException();
        }
        foreach ($keys as $key) {
            if (!is_string($environment[$key]) || str_contains($environment[$key], "\0")) {
                throw new RuntimeException();
            }
        }
    }

    /**
     * Shared bounded supervisor. Script, arguments and error mapping are fixed
     * by the two public ports, never selected by the task or its environment.
     * @param list<string> $arguments
     * @param array<int,string> $canonicalErrors
     */
    private static function supervise(
        #[\SensitiveParameter] string $taskJson,
        string $expectedModel,
        string $trustedCheckoutRoot,
        string $phpExecutable,
        #[\SensitiveParameter] array $trustedEnvironment,
        string $scriptName,
        array $arguments,
        array $canonicalErrors,
        int $deadlineMs,
    ): string {
        $process = null;
        $pipes = [];
        $terminated = false;
        $failure = self::DENIED;
        try {
            if ($taskJson === '' || strlen($taskJson) > 2048 ||
                $deadlineMs < 50 || $deadlineMs > 60000 ||
                preg_match('/\A[a-z0-9][a-z0-9._-]{2,63}\z/D', $expectedModel) !== 1) {
                throw new RuntimeException();
            }

            // Resolve only the fixed executable beneath the host's checkout.
            // File custody and the persistent database remain host/Agents duties.
            if ($trustedCheckoutRoot === '' || str_contains($trustedCheckoutRoot, "\0") ||
                !str_starts_with($phpExecutable, '/') || str_contains($phpExecutable, "\0")) {
                throw new RuntimeException();
            }
            $root = @realpath($trustedCheckoutRoot);
            $php = @realpath($phpExecutable);
            if ($root === false || !is_dir($root) || $php === false ||
                !is_file($php) || !is_executable($php)) {
                throw new RuntimeException();
            }
            $script = @realpath($root.'/tools/'.$scriptName);
            if ($script === false || !is_file($script) || !is_readable($script) ||
                basename($script) !== $scriptName ||
                !str_starts_with($script, rtrim($root, '/').'/')) {
                throw new RuntimeException();
            }

            $started = hrtime(true);
            // Array argv avoids a shell. An explicit environment never inherits
            // the parent's credentials, proxy variables, PHPRC or library path.
            $process = @proc_open(
                [$php, $script, ...$arguments],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $root,
                $trustedEnvironment,
            );
            if (!is_resource($process) || count($pipes) !== 3) throw new RuntimeException();
            foreach ($pipes as $pipe) {
                if (!is_resource($pipe) || !stream_set_blocking($pipe, false)) {
                    throw new RuntimeException();
                }
            }
            $offset = 0;
            $length = strlen($taskJson);
            $inputFailed = false;
            $stdinClosed = false;
            $stdout = '';
            $stderr = '';
            $observedExit = null;
            while (true) {
                if (hrtime(true) - $started > $deadlineMs * 1000000) throw new RuntimeException();
                if (!$stdinClosed) {
                    $written = @fwrite($pipes[0], substr($taskJson, $offset));
                    if ($written === false) {
                        // An early disabled/error exit may close stdin first.
                        // Drain its bounded output before deciding its result.
                        $inputFailed = true;
                    } else {
                        $offset += $written;
                    }
                    if ($inputFailed || $offset === $length) {
                        @fclose($pipes[0]);
                        $stdinClosed = true;
                    }
                }
                $out = @fread($pipes[1], 8193 - strlen($stdout));
                $err = @fread($pipes[2], 257 - strlen($stderr));
                if ($out === false || $err === false) throw new RuntimeException();
                $stdout .= $out;
                $stderr .= $err;
                if (strlen($stdout) > 8192 || strlen($stderr) > 256) throw new RuntimeException();
                $status = @proc_get_status($process);
                if (!is_array($status)) throw new RuntimeException();
                if (!$status['running']) {
                    $terminated = true;
                    if ($observedExit === null) $observedExit = $status['exitcode'];
                    if (!$stdinClosed) {
                        @fclose($pipes[0]);
                        $stdinClosed = true;
                        $inputFailed = true;
                    }
                    // Exit is not EOF: consume all buffered output before
                    // accepting success or either canonical error contract.
                    if (feof($pipes[1]) && feof($pipes[2])) {
                        if ($observedExit === 0 && !$inputFailed && $offset === $length &&
                            $stdout !== '' && $stderr === '') {
                            return $stdout;
                        }
                        $canonicalError = $canonicalErrors[$observedExit] ?? null;
                        if ($stdout === '' && is_string($canonicalError) && $stderr === $canonicalError."\n") {
                            $failure = $canonicalError;
                        }
                        throw new RuntimeException();
                    }
                }
                usleep(10000);
            }
        } catch (Throwable) {
            // Only a fully drained, exact canonical exit selects another code.
            // No stdout/stderr, task, secret or previous exception is surfaced.
            throw new RuntimeException($failure);
        } finally {
            if (is_resource($process) && !$terminated) @proc_terminate($process, 9);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) @fclose($pipe);
            }
            if (is_resource($process)) @proc_close($process);
        }
    }
}
