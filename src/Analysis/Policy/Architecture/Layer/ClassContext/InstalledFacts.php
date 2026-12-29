<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Core\Symbol\ClassNameSpelling;

/** One binding's exact answers. Only the first lookup adds declaration relations. */
final class InstalledFacts
{
    /** @var array<string, ExternalSupertypes> */
    private array $answers = [];

    /** @param Closure(string): ?ExternalSupertypes $read */
    public function __construct(
        private readonly DeclarationRelationIndex $relations,
        private readonly Closure $read,
        private readonly ?AssignmentWork $work,
    ) {}

    public function known(string $fqn): bool
    {
        return isset($this->answers[$fqn]->declaredSpelling);
    }

    public function lookup(string $fqn): ExternalSupertypes
    {
        if (isset($this->answers[$fqn])) {
            return $this->answers[$fqn];
        }
        $this->work?->reserve(1);
        $facts = ($this->read)($fqn) ?? ExternalSupertypes::notPlaced();
        $this->work?->external($facts);
        $this->work?->growing(\count($this->answers));
        $this->answers[$fqn] = $facts;
        if ($facts->declaredSpelling !== null && $facts->classType !== null) {
            $this->relations->addExternal($fqn, $facts);
        }

        return $facts;
    }

    public function declares(string $fqn): bool
    {
        $facts = $this->lookup($fqn);

        if (!$facts->placed) {
            return false;
        }
        $this->work?->bytes(\strlen($fqn));

        return $facts->declaredSpelling === ltrim($fqn, '\\');
    }

    public function spelling(string $fqn): ?string
    {
        $this->work?->bytes(\strlen($fqn));
        $identity = ClassNameSpelling::fold($fqn);
        foreach ($this->answers as $facts) {
            $this->work?->reserve(1);
            $this->work?->bytes(\strlen($facts->declaredSpelling ?? ''));
            if ($facts->declaredSpelling !== null && ClassNameSpelling::fold($facts->declaredSpelling) === $identity) {
                return $facts->declaredSpelling;
            }
        }
        $facts = $this->lookup($fqn);

        return $facts->placed ? $facts->declaredSpelling : null;
    }
}
