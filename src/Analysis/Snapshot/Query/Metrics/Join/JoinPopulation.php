<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics\Join;

use Closure;
use Qualimetrix\Analysis\Snapshot\Query\Graph\QuestionNames;
use UnexpectedValueException;

/**
 * @phpstan-type Owners array<string,string|bool>
 * @phpstan-type Occurrences list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency>
 * @phpstan-type JoinInput array{
 *     dependencies: Occurrences,
 *     declarations: list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration>,
 *     names: QuestionNames,
 *     owners: Owners,
 *     observedNames: list<string>,
 *     provisional: bool,
 *     marks: (callable(string,string,string):bool)|null
 * }
 */
final class JoinPopulation
{
    public readonly QuestionNames $names;
    /** @var Owners */
    private readonly array $owners;
    /** @var array<string,list<string>> */
    private array $declarations = [];

    /**
     * @param JoinInput $input
     * @param Closure(int):void $checkpoint
     */
    public function __construct(array $input, Closure $checkpoint)
    {
        $this->names = $input['names'];
        $names = $input['observedNames'];
        $this->owners = $input['owners'];
        foreach ($names as $name) {
            if (!isset($this->owners[$name])) {
                throw new UnexpectedValueException('Missing view assignment.');
            }
        }
        if (\count($this->owners) !== \count($names)) {
            throw new UnexpectedValueException('Unexpected view assignment.');
        }
        foreach ($input['declarations'] as $position => $fact) {
            $checkpoint(4096 + 128 * $position);
            $path = $fact->declaration;
            $this->declarations[$this->names->endpoint($path->logical->toString())][] = $path->toCanonical();
        }
    }

    /** @return list<string> */
    public function declarations(string $name): array
    {
        return $this->declarations[$name] ?? [];
    }

    public function exclusion(string $name): ?string
    {
        $membership = $this->owners[$name] ?? null;
        if ($membership === null) {
            return 'outside';
        }
        if ($membership === true) {
            return 'uncertain';
        }

        return $membership === false ? 'unassigned' : null;
    }

    /** Only called after both endpoints have passed the certainty check. */
    public function owner(string $name): string
    {
        $owner = $this->owners[$name];

        return \is_string($owner) ? $owner : throw new UnexpectedValueException('Expected a definite owner.');
    }
}
