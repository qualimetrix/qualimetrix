<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\FindingProjection\Contract;

use Qualimetrix\Analysis\Run\Contract\Movement\MovementRequest;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;

final readonly class GitScopeRequest
{
    /**
     * @param list<RelativePath> $paths Frozen, project-relative PHP destinations.
     * @param array<string, array{version: string, lines: list<array{int, int}>}> $candidates
     */
    public function __construct(
        public string $reference,
        public AbsolutePath $projectRoot,
        public bool $includeParentNamespaces,
        public array $paths,
        public array $candidates = [],
        public ?MovementRequest $movement = null,
    ) {}
}
