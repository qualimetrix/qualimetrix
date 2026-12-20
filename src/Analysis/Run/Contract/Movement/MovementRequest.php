<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Movement;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;

/** Parent-process evidence for exactly one Git comparison. */
final readonly class MovementRequest
{
    /** @param list<SourceChange>|null $changes Null when observation failed; an empty list proves no local changes. */
    public function __construct(
        public MovementSelection $selection,
        public BaseSourceInterface $source,
        public ?array $changes,
    ) {}

    /** @return array<string, SourceVersionInterface> */
    public function versions(): array
    {
        $versions = [];
        foreach ($this->changes ?? [] as $change) {
            $right = $change->current;
            if ($right !== null && $right->regular && $right->version !== null) {
                $versions[$right->path->value()] = $right->version;
            }
        }

        return $versions;
    }
}
