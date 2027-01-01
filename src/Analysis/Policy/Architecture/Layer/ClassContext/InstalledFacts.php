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
    public private(set) array $answers = [];

    /**
     * @param Closure(string): ?ExternalSupertypes $read
     * @param array<string, ExternalSupertypes>|null $observed
     */
    public function __construct(
        private readonly DeclarationRelationIndex $relations,
        private readonly Closure $read,
        private readonly ?AssignmentWork $work,
        private readonly HeaderSources $headers,
        private readonly ?array $observed,
    ) {}

    public function known(string $fqn): bool
    {
        return isset($this->answers[$fqn]->declaredSpelling);
    }

    /** A materialized source can settle its own method without following any new links. */
    public function terminalMethod(string $name): ?bool
    {
        if (!$this->known($name)) {
            return null;
        }
        $answer = $this->answers[$name];
        if ($answer->declaresToString) {
            return true;
        }

        return [$answer->parent, $answer->interfaces, $answer->traits, $answer->aliasesTraitMethodAsToString]
            === [null, [], [], false] ? false : null;
    }

    /** @return iterable<string> References only; neither spelling of the source is a target. */
    public static function targets(ExternalSupertypes $answer): iterable
    {
        if ($answer->parent !== null) {
            yield $answer->parent;
        }
        yield from $answer->interfaces;
        yield from $answer->traits;
    }

    public function lookup(string $fqn): ExternalSupertypes
    {
        if (isset($this->answers[$fqn])) {
            return $this->answers[$fqn];
        }
        $this->work?->reserve(1);
        $answer = $this->observed === null ? ($this->read)($fqn) : $this->observed($fqn);
        $facts = $answer ?? ExternalSupertypes::notPlaced();
        $this->work?->external($facts);
        $this->work?->growing(\count($this->answers));
        $this->answers[$fqn] = $facts;
        if ($facts->declaredSpelling !== null && $facts->classType !== null) {
            $this->relations->addExternal($fqn, $facts);
        }

        return $facts;
    }

    private function observed(string $name): ?ExternalSupertypes
    {
        if ($this->headers->project($name)) {
            return null;
        }
        $answer = $this->observed[$name] ?? null;
        if ($answer === null || $answer->declaredSpelling === null) {
            return $answer;
        }
        if ($this->headers->project($answer->declaredSpelling)) {
            return null;
        }
        $this->work?->external($answer);
        $this->work?->checkMemory(512 + 32 * (\count($answer->interfaces) + \count($answer->traits)));
        $target = $this->headers->installedTarget(...);

        return new ExternalSupertypes(
            $answer->placed,
            $answer->declaredSpelling,
            $answer->classType,
            $answer->parent === null ? null : $target($answer->parent),
            array_map($target, $answer->interfaces),
            array_map($target, $answer->traits),
            $answer->declaresToString,
            $answer->aliasesTraitMethodAsToString,
            $answer->unreadable,
        );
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
