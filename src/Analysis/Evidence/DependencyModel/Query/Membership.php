<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Query;

use Closure;

/**
 * @phpstan-type Assignment array{groups: list<string>, uncertain: bool, provisional: bool}
 * @phpstan-type Labels array{groups: array<string, string>, uncertain: bool, provisional: bool}
 */
final class Membership
{
    /** @var array<string, Labels> */
    private array $byClass = [];

    /** @var (Closure(string): Assignment)|null */
    private readonly ?Closure $resolve;

    private bool $uncertain = false;
    private bool $provisional = false;

    /** @param (callable(string): Assignment)|null $groups */
    public function __construct(?callable $groups)
    {
        $this->resolve = $groups === null ? null : $groups(...);
    }

    /** @return array{uncertain: bool, provisional: bool} */
    public function coverage(): array
    {
        return ['uncertain' => $this->uncertain, 'provisional' => $this->provisional];
    }

    public function crosses(string $from, string $to): bool
    {
        $source = $this->forClass($from);
        $target = $this->forClass($to);
        // Contenders are alternatives. Combining them can invent a cycle from one edge.
        if ($source['uncertain'] || $target['uncertain']) {
            return false;
        }
        $left = $source['groups'];
        $right = $target['groups'];

        return $left !== [] && $right !== [] && (\count($left) > 1 || $left !== $right);
    }

    /** @return Labels */
    public function forClass(string $class): array
    {
        if (isset($this->byClass[$class])) {
            return $this->byClass[$class];
        }
        $assignment = $this->resolve === null
            ? ['groups' => [$class], 'uncertain' => false, 'provisional' => false]
            : ($this->resolve)($class);
        $this->uncertain = $this->uncertain || $assignment['uncertain'];
        $this->provisional = $this->provisional || $assignment['provisional'];
        $labels = [];
        foreach ($assignment['groups'] as $name) {
            $labels[$name] = $name;
        }

        return $this->byClass[$class] = [
            'groups' => $labels,
            'uncertain' => $assignment['uncertain'],
            'provisional' => $assignment['provisional'],
        ];
    }
}
