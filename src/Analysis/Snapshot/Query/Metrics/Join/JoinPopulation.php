<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Query\Metrics\Join;

use Closure;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use UnexpectedValueException;

/**
 * @phpstan-type Membership array{groups:list<string>,uncertain:bool,provisional:bool}
 * @phpstan-type Occurrences list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency>
 * @phpstan-type JoinInput array{
 *     dependencies: Occurrences,
 *     declarations: list<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration>,
 *     canonicalByFold: array<string,string>,
 *     statusByFold: array<string,'declared'|'external'|'unresolved'>,
 *     groupings: iterable<string,Membership>,
 *     observedNames: list<string>,
 *     provisional: bool,
 *     marks: (callable(string,string,string):bool)|null
 * }
 */
final class JoinPopulation
{
    /** @var array<string,string> */
    private readonly array $canonicalByFold;
    /** @var array<string,string> */
    private readonly array $statusByFold;
    /** @var array<string,Membership> */
    private array $owners = [];
    /** @var array<string,list<string>> */
    private array $declarations = [];

    /**
     * @param JoinInput $input
     * @param Closure(int):void $checkpoint
     */
    public function __construct(array $input, Closure $checkpoint)
    {
        $this->canonicalByFold = $input['canonicalByFold'];
        $this->statusByFold = $input['statusByFold'];
        $names = $input['observedNames'];
        foreach ($input['groupings'] as $name => $membership) {
            $checkpoint(2048 + 96 * \count($this->owners));
            if (isset($this->owners[$name])) {
                throw new UnexpectedValueException('Duplicate view assignment.');
            }
            $this->owners[$name] = $membership;
        }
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
            $this->declarations[$this->canonical($path->logical->toString())][] = $path->toCanonical();
        }
    }

    public function canonical(string $observed): string
    {
        return $this->canonicalByFold[ClassNameSpelling::fold($observed)];
    }

    /** @return list<string> */
    public function declarations(string $name): array
    {
        return $this->declarations[$name] ?? [];
    }

    public function status(string $name): string
    {
        return $this->statusByFold[ClassNameSpelling::fold($name)];
    }

    public function exclusion(string $name): ?string
    {
        $membership = $this->owners[$name] ?? null;
        if ($membership === null) {
            return 'outside';
        }
        if ($membership['uncertain']) {
            return 'uncertain';
        }

        return $membership['groups'] === [] ? 'unassigned' : null;
    }

    /** Only called after both endpoints have passed the certainty check. */
    public function owner(string $name): string
    {
        return $this->owners[$name]['groups'][0];
    }
}
