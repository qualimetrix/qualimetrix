<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;

/** Typed result of asking whether absent named types can be reported. */
final readonly class UnmatchedTypeJudgement
{
    /**
     * @param list<UnmatchedTypeOccurrence> $occurrences
     * @param list<ProjectScopeDoor> $withheldBy
     */
    public function __construct(
        public array $occurrences,
        public array $withheldBy,
        public bool $installConsulted,
    ) {}

    /**
     * Collapse template copies within each view, preserving authored order across views.
     *
     * @param list<list<LayerDefinition|TemplateLayerDefinition>> $partitions
     *
     * @return list<NamedType>
     */
    public static function declaredTypes(array $partitions): array
    {
        return array_merge(...array_map(UnmatchedTypeOccurrence::declared(...), $partitions));
    }

    public function isJudged(): bool
    {
        return $this->withheldBy === [] && $this->installConsulted;
    }

    public function notJudgedWarning(): ?string
    {
        if ($this->occurrences === [] || $this->isJudged()) {
            return null;
        }

        $reasons = [];
        if ($this->withheldBy !== []) {
            $reasons[] = 'project scope is narrowed by ' . implode(', ', array_map(
                static fn($door): string => $door->value,
                $this->withheldBy,
            ));
        }
        if (!$this->installConsulted) {
            $reasons[] = 'the project Composer install was not read';
        }

        return \sprintf('Architecture unmatched type names were not judged: %s.', implode('; ', $reasons));
    }
}
