<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Observation;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Core\Symbol\SymbolPath;
use UnexpectedValueException;

/**
 * Restartable, exact-spelling reads. All projections contain only arrays and scalar values or null.
 *
 * @qmx-threshold coupling.cbo 21 -- Replay, export, diff and graph questions read the same verified assignment evidence.
 */
abstract readonly class AssignmentEvidence
{
    /**
     * Verify the restored names, declaration origins and contexts against one closed replay.
     *
     * @param array{bool, bool, list<string>|null} $schedule Prepared, queried and canonical metric questions.
     *
     * @throws UnexpectedValueException
     */
    abstract public function verifyGraph(
        DependencyFactsInterface $graph,
        ExternalSupertypeSourceInterface $closed,
        array $schedule,
        int $maxEntries,
        int $maxBytes,
    ): void;

    /**
     * The metric index can change encounter order when a later spelling wins.
     * Require each logical declaration once, then follow the recorded order.
     *
     * @param list<string>|null $paths
     * @param list<SymbolPath> $universe
     * @param Closure(SymbolPath):void $charge
     *
     * @return list<SymbolPath>
     */
    final protected static function questions(?array $paths, array $universe, Closure $charge): array
    {
        if ($paths === null) {
            return [];
        }
        if (\count($paths) !== \count($universe)) {
            throw new UnexpectedValueException('Incomplete assignment walk.');
        }
        $remaining = [];
        foreach ($universe as $path) {
            $charge($path);
            $remaining[$path->toCanonical()] = $path;
        }
        $questions = [];
        foreach ($paths as $key) {
            $questions[] = $remaining[$key] ?? throw new UnexpectedValueException('Invalid assignment question.');
            unset($remaining[$key]);
        }

        return $questions;
    }

    /** @return iterable<array<string,mixed>> Ordered semantic entries before expansion. */
    private function entries(): iterable
    {
        foreach ($this->viewNames() as $view) {
            yield from $this->policy($view)['entries'];
        }
    }

    final protected function hasTemplates(): bool
    {
        foreach ($this->entries() as $entry) {
            if ($entry['template'] === true) {
                return true;
            }
        }

        return false;
    }

    /** @return iterable<string> Named types in the same order as the configuration normalizers. */
    final protected function namedTypes(): iterable
    {
        foreach ($this->entries() as $entry) {
            foreach ([$entry['membership'], $entry['exclude']] as $criteria) {
                foreach (['attributes', 'memberAttributes', 'implements', 'extends'] as $kind) {
                    yield from $criteria[$kind] ?? [];
                }
            }
        }
    }

    abstract public function equivalentTo(self $other): bool;

    /** @return list<string> */
    abstract public function observedNames(): array;

    /** @return list<string> */
    abstract public function viewNames(): array;

    /** @return list<array{membership:array<string,mixed>,exclude:array<string,mixed>|null}> */
    abstract public function entryCriteria(): array;

    /** @return array<string,string> Declared FQN to one byte per ordered clause (1, 0 or ?). Empty without clauses. */
    abstract public function entryOutcomes(): array;

    abstract public function maxReachWork(): int;

    /** @return array{hasDeclaredEntries:bool,emptyTemplates:list<string>,absorbedBindings:list<array{name:string,template:string,takenBy:list<string>}>,layers:list<string>,provisional:bool} */
    abstract public function metadata(string $viewName): array;

    /** @return array<string, mixed>|null Null unless required by a view or an entry criterion. */
    abstract public function context(string $observedName): ?array;

    /** @return array<string, mixed> */
    abstract public function policy(string $viewName): array;

    /** @return list<array<string, mixed>> */
    abstract public function definitions(string $viewName): array;

    /** @return iterable<array{viewName:string,observedName:string,edgeEndOnly:bool,...<string,mixed>}> */
    abstract public function assignments(): iterable;

    /** @return array<string, mixed> */
    abstract public function explain(string $observedName, string $viewName, int $layerIndex): array;
}
