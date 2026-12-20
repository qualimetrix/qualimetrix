<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Git\Comparison\GitComparison;
use Qualimetrix\Reporting\FindingProjection\Contract\GitScopeRequest;

/**
 * Result of resolving git scope from CLI input.
 *
 * Contains the resolved paths, frozen projection request, scope references and the
 * explicit project root.
 *
 * The explicit {@see $projectRoot} replaces the previous indirection through
 * {@see GitClient}, where a `getProjectRoot()` accessor invited the same VO
 * to be re-extracted from a downstream service and silently mismatched with
 * a different injected value.
 */
final readonly class GitScopeResolution
{
    public ?GitScopeRequest $request;

    /**
     * @param list<AbsolutePath> $paths
     */
    public function __construct(
        public array $paths,
        ?GitComparison $comparison,
        public ?GitScope $reportScope,
        public AbsolutePath $projectRoot,
    ) {
        $this->request = $comparison?->request($projectRoot);
    }

    /** @return array<string, BlobVersion> */
    public function sourceVersions(): array
    {
        return array_map(static fn(array $candidate): BlobVersion => new BlobVersion($candidate['version']), $this->request->candidates ?? []);
    }
}
