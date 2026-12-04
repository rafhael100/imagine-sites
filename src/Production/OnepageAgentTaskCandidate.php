<?php
declare(strict_types=1);

namespace Imagine\Sites\Production;

use RuntimeException;
use Throwable;

/** Exact synthetic task from Sites #579, now reusable without invoking its mock. */
final class OnepageAgentTaskCandidate
{
    public const AGENT_VERSION = 'imagine.onepage-agent.mock.v1';

    public static function fromBrief(BriefSnapshotInput $brief): string
    {
        try {
            if ($brief->productCode !== 'onepage') throw new RuntimeException();
            $binding = implode("\0", [
                $brief->tenantRef, $brief->orderRef, $brief->siteRef,
                $brief->contractRef, (string)$brief->contractRevision,
                $brief->snapshotRef, (string)$brief->sourceVersion,
                (string)$brief->briefRevision, $brief->manifestSha256,
                $brief->payloadSha256, self::AGENT_VERSION,
            ]);
            $task = [
                'schemaVersion' => 'sites.onepage-agent-task.v1',
                'taskRef' => 'task-'.substr(hash('sha256', "sites.onepage-agent-task.v1\0".$binding), 0, 32),
                'correlationRef' => 'corr-'.substr(hash('sha256', "sites.onepage-agent-correlation.v1\0".$binding), 0, 32),
                'agentVersion' => self::AGENT_VERSION,
                'briefRevision' => $brief->briefRevision,
                'briefSha256' => $brief->payloadSha256,
                'copyHints' => [
                    'subject' => 'Serviços demonstrativos de manutenção de bicicletas',
                    'audience' => 'Público inteiramente fictício',
                    'tone' => 'Clareza e acessibilidade',
                ],
            ];
            $json = json_encode($task, JSON_THROW_ON_ERROR |
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (strlen($json) > 2048) throw new RuntimeException();
            return $json;
        } catch (Throwable) {
            throw new RuntimeException('ONEPAGE_AGENT_TASK_DENIED');
        }
    }
}
