<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CircularDependency\Edge;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyRelationTokens;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionWordSet;

/**
 * Which dependency records may form a cycle.
 *
 * The graph keeps one record per use site, so two classes can be joined by
 * several records of different kinds. The filter judges records, not class
 * pairs: a pair stays a cycle edge while any one of its records is admitted.
 * A cycle that runs through an ignored kind therefore survives when the same
 * link is also an ordinary dependency.
 */
final readonly class CycleEdgeFilter
{
    /** @var array<string, true> */
    private array $ignored;

    /** @param list<DependencyType> $ignoredKinds */
    private function __construct(array $ignoredKinds)
    {
        $ignored = [];
        foreach ($ignoredKinds as $kind) {
            $ignored[$kind->value] = true;
        }
        $this->ignored = $ignored;
    }

    public static function optionShape(): RuleOptionShape
    {
        return RuleOptionShape::listOf(
            RuleOptionShape::words(RuleOptionWordSet::of(...DependencyRelationTokens::acceptedTokens())),
        )->orNull();
    }

    /**
     * @param list<string> $tokens
     *
     * @return list<DependencyType>
     */
    public static function expandRelations(array $tokens): array
    {
        $kinds = [];
        foreach ($tokens as $token) {
            $expanded = DependencyRelationTokens::expand($token)
                ?? throw new LogicException(\sprintf('Undeclared relation token "%s" reached circular-dependency options.', $token));
            foreach ($expanded as $kind) {
                $kinds[] = $kind;
            }
        }

        return $kinds;
    }

    public static function none(): self
    {
        return new self([]);
    }

    /** @param list<DependencyType> $kinds */
    public static function ignoring(array $kinds): self
    {
        return new self($kinds);
    }

    public function admits(Dependency $dependency): bool
    {
        return !isset($this->ignored[$dependency->type->value]);
    }
}
