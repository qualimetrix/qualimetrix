<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Git\Comparison\GitComparison;
use Qualimetrix\Infrastructure\Git\Comparison\MovementSources;
use Qualimetrix\Reporting\FindingProjection\Contract\GitScopeRequest;

/**
 * Result of resolving git scope from CLI input.
 *
 * Contains the resolved paths, frozen projection request and the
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
    public ?MovementRequest $movement;

    /**
     * @param list<AbsolutePath> $paths
     */
    public function __construct(
        public array $paths,
        ?GitComparison $comparison,
        public AbsolutePath $projectRoot,
        ?MovementSelection $selection = null,
    ) {
        $this->movement = $comparison !== null && $selection !== null
            ? MovementSources::request($comparison, $projectRoot, $selection)
            : null;
        $this->request = $comparison?->request($projectRoot, movement: $this->movement);
    }

    /** @return array<string, SourceVersionInterface> */
    public function sourceVersions(): array
    {
        $candidates = $this->request->candidates ?? [];
        // Even an unknown movement version owns its destination.
        foreach ($this->movement->changes ?? [] as $change) {
            if ($change->current !== null) {
                unset($candidates[$change->current->path->value()]);
            }
        }

        return ($this->movement?->versions() ?? [])
            + array_map(static fn(array $candidate): BlobVersion => new BlobVersion($candidate['version']), $candidates);
    }
}
