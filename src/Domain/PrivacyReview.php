<?php

declare(strict_types=1);

namespace Imagine\Sites\Domain;

use Imagine\Sites\Production\InertPreviewAudit;
use Imagine\Sites\Production\ReleaseArtifact;
use Imagine\Sites\Production\SiteBrief;
use Imagine\Sites\Production\StaticSiteRenderer;

/** Synthetic technical evidence only. No Portal authorization or legal certification. */
final readonly class PrivacyReview
{
    private function __construct(private ReleaseManifest $release) {}

    /** @param array<string, string> $visualDigests Digests observed by independent desktop and mobile checks. */
    public static function inspect(ReleaseManifest $release, SiteBrief $brief, ReleaseArtifact $artifact, array $visualDigests): ?self
    {
        if ($brief->privacy === null || !hash_equals($release->digest, $artifact->digest)
            || ($visualDigests['desktop'] ?? null) !== $artifact->digest
            || ($visualDigests['mobile'] ?? null) !== $artifact->digest
            || !InertPreviewAudit::isSafe($artifact->html)
            || (new StaticSiteRenderer())->render($brief)->html !== $artifact->html) {
            return null;
        }
        return new self($release);
    }

    public function covers(ReleaseManifest $release): bool
    {
        return $this->release->tenantRef === $release->tenantRef
            && $this->release->siteRef === $release->siteRef
            && $this->release->releaseRef === $release->releaseRef
            && hash_equals($this->release->digest, $release->digest);
    }
}
