<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

/** Repeated traversals use independent cursors over one held image. */
interface ImageSessionInterface
{
    public function terminal(): string;

    /**
     * Each traversal has its own generator. On decoder failure, throw into the suspended
     * generator before propagating the failure: trace arguments can keep it alive.
     *
     * @return iterable<string>
     */
    public function records(string $section): iterable;

    /**
     * Exactly count contiguous records, starting at a one-based position within the section.
     *
     * @return iterable<string>
     */
    public function recordRange(string $section, int $first, int $count): iterable;

    /** @return iterable<array{int,string,string,?int,string}> At most one exact byte match. */
    public function subjectByCanonical(string $canonical): iterable;

    /** @return iterable<array{int,string,string,?int,string}> At most one row. */
    public function subjectById(int $id): iterable;

    /** @return iterable<array{int,string,string,?int,string}> Logical and declaration subjects in ID order. */
    public function classSubjects(): iterable;

    /**
     * @param 'definitions'|'subjects'|'values' $relation
     *
     * @return ($relation is 'definitions' ? iterable<array{int,string,string,string}> :
     *     ($relation is 'subjects' ? iterable<array{int,string,string,?int,string}> :
     *     iterable<array{int,int,int,int|float|null,?string,int}>))
     */
    public function measurements(string $relation): iterable;

    /**
     * Values of one positive subject ID in ascending definition order.
     *
     * @return iterable<array{int,int,int,int|float|null,?string,int}>
     */
    public function valuesForSubject(int $subject): iterable;

    /**
     * Values of one positive definition ID in index order (number descending, then subject).
     * The caller checks subject uniqueness and computes the final numeric ranking.
     *
     * @return iterable<array{int,int,int,int|float|null,?string,int}>
     */
    public function valuesForDefinition(int $definition): iterable;

    public function verify(): void;

    /** Check retained heap and the next allocation against the original read allowance. */
    public function checkpoint(int $bytes): void;

    /** Invalidate all cursors only on failed admission or session-wide failure. Best effort, including repeated calls. */
    public function release(): void;
}
