<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Observation;

/** Restartable projections of recorded facts. Only independent replay establishes their semantics. */
interface AssignmentRead
{
    /** @return list<string> */
    public function observedNames(): array;

    /** @return list<string> */
    public function viewNames(): array;

    /** @return list<array{membership:array<string,mixed>,exclude:array<string,mixed>|null}> */
    public function entryCriteria(): array;

    /** @return array<string,string> Declared FQN to one byte per ordered clause (1, 0 or ?). Empty without clauses. */
    public function entryOutcomes(): array;

    public function maxReachWork(): int;

    /** @return array{hasDeclaredEntries:bool,emptyTemplates:list<string>,absorbedBindings:list<array{name:string,template:string,takenBy:list<string>}>,layers:list<string>,provisional:bool} */
    public function metadata(string $viewName): array;

    /** @return array<string, mixed>|null Null unless required by a view or an entry criterion. */
    public function context(string $observedName): ?array;

    /** @return array<string, mixed> */
    public function policy(string $viewName): array;

    /** @return list<array<string, mixed>> */
    public function definitions(string $viewName): array;

    /** @return iterable<array{viewName:string,observedName:string,edgeEndOnly:bool,...<string,mixed>}> */
    public function assignments(): iterable;

    /** @return array<string, mixed> */
    public function explain(string $observedName, string $viewName, int $layerIndex): array;

    public function exposed(string $observedName, string $viewName, int $layerIndex): bool;
}
