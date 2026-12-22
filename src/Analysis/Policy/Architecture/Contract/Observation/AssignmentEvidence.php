<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Observation;

/** Restartable, exact-spelling reads. All projections contain only arrays and scalar values or null. */
abstract readonly class AssignmentEvidence
{
    abstract public function equivalentTo(self $other): bool;

    /** @return list<string> */
    abstract public function observedNames(): array;

    /** @return list<string> */
    abstract public function viewNames(): array;

    /** @return array{hasDeclaredEntries:bool,emptyTemplates:list<string>,layers:list<string>,provisional:bool} */
    abstract public function metadata(string $viewName): array;

    /** @return array<string, mixed>|null Null without views. */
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
