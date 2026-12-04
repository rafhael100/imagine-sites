<?php
declare(strict_types=1);

namespace Imagine\Sites\Production;

use Closure;
use RuntimeException;
use Throwable;

/**
 * Consume the distinct Agents provider receipt without impersonating a mock.
 * The host injects trusted request preparation and worker ports. Neither may
 * come from customer input. This class authenticates no source or transport:
 * matching a receipt is not proof of a real API call or business authority.
 * The task remains the fixed, fictional OnePage protocol used by Sites #579.
 */
final class OnepageProviderCopyCandidate
{
    public const WORKER_VERSION = 'imagine.onepage-responses-worker.v1';
    private const DENIED = 'ONEPAGE_PROVIDER_COPY_DENIED';
    private const COPY_KEYS = ['schemaVersion', 'headline', 'description', 'callToAction', 'benefits'];

    /**
     * @param ?Closure $prepareRequest (taskJson, model) -> exact Agents Boundary request JSON
     * @param ?Closure $providerWorker (taskJson, model) -> exact provider receipt JSON
     * @return array{taskJson:string,acceptedCopyJson:string,editorialJson:string,artifact:ReleaseArtifact,evidence:array<string,mixed>}
     */
    public static function execute(
        string $manifestBytes,
        string $sourceBytes,
        string $officialSyntheticBrand,
        string $expectedModel,
        ?Closure $prepareRequest = null,
        ?Closure $providerWorker = null,
    ): array {
        $outputLevel = ob_get_level();
        if (!ob_start()) throw new RuntimeException(self::DENIED);
        try {
            if ($prepareRequest === null || $providerWorker === null ||
                preg_match('/\A[a-z0-9][a-z0-9._-]{2,63}\z/D', $expectedModel) !== 1) {
                throw new RuntimeException();
            }
            $brief = BriefSnapshotInput::fromJson($manifestBytes, $sourceBytes);
            // Fail before invoking the worker if the independently supplied
            // brand cannot enter the existing renderer's domain contract.
            new SiteBrief('onepage', $officialSyntheticBrand, 'Preflight',
                'Preflight', 'Preflight', ['Preflight']);
            if (preg_match('/\A\p{White_Space}*\z/u', $officialSyntheticBrand) !== 0) {
                throw new RuntimeException();
            }
            $taskJson = OnepageAgentTaskCandidate::fromBrief($brief);
            $task = BriefCandidateJson::decode($taskJson, 2048);
            $taskHash = hash('sha256', $taskJson);

            // This is a separate trusted preflight result, never a request
            // hash accepted from the worker's own receipt as its expectation.
            $requestJson = $prepareRequest($taskJson, $expectedModel);
            if (!is_string($requestJson)) throw new RuntimeException();
            self::request($requestJson, $expectedModel);
            $requestHash = hash('sha256', $requestJson);
            $clientRequestId = 'onepage-'.hash('sha256', self::WORKER_VERSION."\n".
                $task->taskRef."\n".$taskHash."\n".$expectedModel."\n".$requestHash);

            // A single call. Durable replay and uncertain-result handling are
            // the worker's responsibility; this consumer never retries it.
            $receiptJson = $providerWorker($taskJson, $expectedModel);
            if (!is_string($receiptJson)) throw new RuntimeException();
            $receipt = BriefCandidateJson::decode($receiptJson, 8192);
            BriefCandidateJson::keys($receipt, [
                'schemaVersion', 'workerVersion', 'executionMode', 'taskRef',
                'correlationRef', 'taskAgentVersion', 'taskSha256',
                'briefRevision', 'briefSha256', 'copy', 'copySha256', 'provider',
            ]);
            if ($receipt->schemaVersion !== 'sites.onepage-provider-response.v1' ||
                $receipt->workerVersion !== self::WORKER_VERSION ||
                $receipt->executionMode !== 'provider-response' ||
                $receipt->taskRef !== $task->taskRef ||
                $receipt->correlationRef !== $task->correlationRef ||
                $receipt->taskAgentVersion !== OnepageAgentTaskCandidate::AGENT_VERSION ||
                $receipt->taskSha256 !== $taskHash ||
                $receipt->briefRevision !== $brief->briefRevision ||
                $receipt->briefSha256 !== $brief->payloadSha256) {
                throw new RuntimeException();
            }
            $provider = $receipt->provider;
            BriefCandidateJson::keys($provider, ['name', 'model', 'responseRef',
                'requestId', 'clientRequestId', 'requestSha256', 'inputTokens', 'outputTokens']);
            if ($provider->name !== 'openai-responses' || $provider->model !== $expectedModel ||
                $provider->requestSha256 !== $requestHash ||
                $provider->clientRequestId !== $clientRequestId ||
                !is_string($provider->responseRef) ||
                preg_match('/\Aresp_[A-Za-z0-9_-]{8,100}\z/D', $provider->responseRef) !== 1 ||
                ($provider->requestId !== null && (!is_string($provider->requestId) ||
                    preg_match('/\Areq_[A-Za-z0-9_-]{1,128}\z/D', $provider->requestId) !== 1))) {
                throw new RuntimeException();
            }
            BriefCandidateJson::integer($provider->inputTokens, 0, 1000000);
            BriefCandidateJson::integer($provider->outputTokens, 0, 700);
            BriefCandidateJson::keys($receipt->copy, self::COPY_KEYS);
            BriefCandidateJson::digest($receipt->copySha256);
            $copy = [];
            foreach (self::COPY_KEYS as $key) $copy[$key] = $receipt->copy->$key;
            $acceptedCopyJson = self::encode($copy);
            if (strlen($acceptedCopyJson) > 4096 ||
                !hash_equals($receipt->copySha256, hash('sha256', $acceptedCopyJson))) {
                throw new RuntimeException();
            }
            // Reuse the current Sites v1 validator and renderer, retaining
            // independently selected product/brand rather than model claims.
            $renderBrief = StructuredCopyCandidate::assemble('onepage', $officialSyntheticBrand, $copy, 4096);
            self::providerCopyLimits($copy);
            $artifact = (new StaticSiteRenderer())->render($renderBrief);
            if (!InertPreviewAudit::isSafe($artifact->html) ||
                !hash_equals($artifact->digest, hash('sha256', $artifact->html)) ||
                $artifact->sizeBytes !== strlen($artifact->html)) {
                throw new RuntimeException();
            }
            $editorialJson = self::encode([
                'productCode' => 'onepage', 'brand' => $renderBrief->brand,
                'headline' => $renderBrief->headline, 'description' => $renderBrief->description,
                'callToAction' => $renderBrief->callToAction, 'benefits' => $renderBrief->benefits,
            ]);

            return [
                'taskJson' => $taskJson, 'acceptedCopyJson' => $acceptedCopyJson,
                'editorialJson' => $editorialJson, 'artifact' => $artifact,
                'evidence' => [
                    'schemaVersion' => 'sites.onepage-provider-evidence.v1',
                    'executionMode' => 'validated-provider-receipt',
                    'taskRef' => $task->taskRef, 'correlationRef' => $task->correlationRef,
                    'taskAgentVersion' => OnepageAgentTaskCandidate::AGENT_VERSION,
                    'workerVersion' => self::WORKER_VERSION,
                    'tenantRef' => $brief->tenantRef, 'orderRef' => $brief->orderRef,
                    'siteRef' => $brief->siteRef, 'sourceVersion' => $brief->sourceVersion,
                    'briefRevision' => $brief->briefRevision,
                    'manifestSha256' => $brief->manifestSha256,
                    'briefSha256' => $brief->payloadSha256, 'taskSha256' => $taskHash,
                    'requestSha256' => $requestHash,
                    'providerReceiptSha256' => hash('sha256', $receiptJson),
                    'providerModel' => $expectedModel, 'providerResponseRef' => $provider->responseRef,
                    'clientRequestId' => $clientRequestId,
                    'inputTokens' => $provider->inputTokens, 'outputTokens' => $provider->outputTokens,
                    'acceptedCopySha256' => hash('sha256', $acceptedCopyJson),
                    'editorialSha256' => hash('sha256', $editorialJson),
                    'htmlSha256' => $artifact->digest,
                    'privatePreviewOnly' => true, 'clientFinalAccepted' => false,
                    'publicationAuthorized' => false, 'canPublish' => false,
                    'canAcceptRealOrders' => false,
                ],
            ];
        } catch (Throwable) {
            throw new RuntimeException(self::DENIED);
        } finally {
            // Trusted ports must not flush/manage buffers. Discard accidental
            // diagnostics; do not expose a task or provider body on any path.
            while (ob_get_level() > $outputLevel) {
                if (!ob_end_clean()) break;
            }
        }
    }

    private static function request(string $json, string $model): void
    {
        $request = BriefCandidateJson::decode($json, 4096);
        BriefCandidateJson::keys($request, ['model', 'store', 'stream', 'max_output_tokens', 'input', 'text']);
        if ($request->model !== $model || $request->store !== false || $request->stream !== false ||
            $request->max_output_tokens !== 700 || !is_array($request->input) || count($request->input) !== 1) {
            throw new RuntimeException();
        }
        $message = $request->input[0];
        BriefCandidateJson::keys($message, ['role', 'content']);
        if ($message->role !== 'user' || !is_array($message->content) || count($message->content) !== 1) {
            throw new RuntimeException();
        }
        $part = $message->content[0];
        BriefCandidateJson::keys($part, ['type', 'text']);
        if ($part->type !== 'input_text' || !is_string($part->text) || trim($part->text) === '' ||
            strlen($part->text) > 2048) throw new RuntimeException();
        BriefCandidateJson::keys($request->text, ['format']);
        $format = $request->text->format;
        BriefCandidateJson::keys($format, ['type', 'name', 'strict', 'schema']);
        if ($format->type !== 'json_schema' || $format->name !== 'imagine_sites_ai_copy_v1' ||
            $format->strict !== true) throw new RuntimeException();
        $schema = $format->schema;
        BriefCandidateJson::keys($schema, ['type', 'additionalProperties', 'properties', 'required']);
        if ($schema->type !== 'object' || $schema->additionalProperties !== false ||
            $schema->required !== self::COPY_KEYS) throw new RuntimeException();
        BriefCandidateJson::keys($schema->properties, self::COPY_KEYS);
        BriefCandidateJson::keys($schema->properties->schemaVersion, ['type', 'enum']);
        if ($schema->properties->schemaVersion->type !== 'string' ||
            $schema->properties->schemaVersion->enum !== ['sites.ai-copy.v1']) throw new RuntimeException();
        foreach (['headline', 'description', 'callToAction'] as $key) {
            BriefCandidateJson::keys($schema->properties->$key, ['type']);
            if ($schema->properties->$key->type !== 'string') throw new RuntimeException();
        }
        BriefCandidateJson::keys($schema->properties->benefits, ['type', 'items']);
        BriefCandidateJson::keys($schema->properties->benefits->items, ['type']);
        if ($schema->properties->benefits->type !== 'array' ||
            $schema->properties->benefits->items->type !== 'string') throw new RuntimeException();
    }

    private static function providerCopyLimits(array $copy): void
    {
        if (count($copy['benefits']) > 4) throw new RuntimeException();
        $texts = [[$copy['headline'], 180], [$copy['description'], 480], [$copy['callToAction'], 80]];
        foreach ($copy['benefits'] as $benefit) $texts[] = [$benefit, 150];
        foreach ($texts as [$text, $limit]) {
            if (mb_strlen($text, 'UTF-8') > $limit ||
                preg_match('/\A\p{White_Space}*\z/u', $text) !== 0 ||
                preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}<>]/u', $text) !== 0) {
                throw new RuntimeException();
            }
        }
    }

    private static function encode(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
