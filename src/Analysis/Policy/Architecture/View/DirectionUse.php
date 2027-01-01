<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;

final readonly class DirectionUse
{
    public ?Provenance $source;
    public ?Provenance $grantSource;
    public ?Provenance $reserveSource;

    /**
     * @param non-empty-list<string> $roots
     * @param list<string>|null $relations Sorted direct relation values, or null for all relations.
     * @param array{Provenance, Provenance, ?Provenance}|null $writers Selection, grant and reserve. Saved policy has no authorship.
     */
    public function __construct(
        public string $from,
        public string $to,
        public array $roots,
        public ?string $reserve = null,
        public ?array $relations = null,
        ?array $writers = null,
    ) {
        $this->source = $writers[0] ?? null;
        $this->grantSource = $writers[1] ?? null;
        $this->reserveSource = $writers[2] ?? null;
    }
}
