<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Analysis\Run\Preparation\CollectionEvidence;
use Qualimetrix\Analysis\Run\Preparation\CollectionTerminals;
use UnexpectedValueException;

/** @phpstan-import-type Selection from SourceRoster */
final class RosterSelection
{
    private const array WALK_FAILURES = [
        'DirectoryLink' => AnalysisFailureKind::DirectorySymlink,
        'FileLink' => AnalysisFailureKind::FileSymlink,
        'StatFailed' => AnalysisFailureKind::UnreadableEntry,
        'Directory' => AnalysisFailureKind::UnreadableDirectory,
        'DanglingLink' => AnalysisFailureKind::NotRegularFile,
        'Special' => AnalysisFailureKind::NotRegularFile,
    ];

    /** @var array<string, string> */
    private array $terminals = [];

    /**
     * @param Selection $selection
     *
     * @return iterable<list<mixed>>
     */
    public static function encode(array $selection): iterable
    {
        yield [
            'selection', $selection['policy'], $selection['problem'], $selection['addresses'] !== null,
            $selection['namedFilesOnly'], $selection['generatedExcluded'], $selection['unlistableOutsideRoot'], $selection['missingBeyondRoot'],
        ];
        yield from self::encodeRoots($selection);
        yield from RosterCandidates::encode($selection);
        foreach ($selection['skips'] as $skip) {
            yield ['skip', ...$skip];
        }
        foreach ($selection['skippedEntries'] as $entry) {
            yield ['skipped', ...$entry];
        }
        foreach (['namedExcluded', 'missingByPaths', 'unlistableOutside', 'hiddenOutsideDirectories'] as $tag) {
            foreach ($selection[$tag] as $path) {
                yield [$tag, $path->value()];
            }
        }
        yield from RosterScope::verdicts($selection['removedCode'], $selection['selectorVerdicts']);
    }

    /**
     * @param Selection $selection
     *
     * @return iterable<list<mixed>>
     */
    private static function encodeRoots(array $selection): iterable
    {
        foreach ($selection['roots'] as $root) {
            yield ['root', ...$root];
        }
        foreach ($selection['addresses'] ?? [] as $input => $address) {
            yield ['address', $input, $address];
        }
        foreach ($selection['links'] ?? [] as $input => $link) {
            yield ['link', $input, $link];
        }
    }

    /**
     * @param list<SourceOutcome> $outcomes
     * @param list<string> $removed
     * @param list<string> $inspection
     *
     * @return array{array<string,mixed>,array<string,string>,array<string,true>}
     */
    public static function read(RosterStream $stream, ObservationBudget $budget, array $outcomes, array $removed, array $inspection): array
    {
        $collection = new CollectionEvidence($outcomes, $removed, $inspection);
        $attempt = new CollectionTerminals($budget->row(...));
        if (!$attempt->collect($collection)) {
            throw new UnexpectedValueException('Invalid collection terminals.');
        }
        $walk = new self();
        $selection = $walk->decode($stream, $collection);
        if (array_intersect_key($attempt->terminals, $walk->terminals) !== []) {
            throw new UnexpectedValueException('Overlapping terminal sets.');
        }

        return [$selection, $attempt->terminals + $walk->terminals, $attempt->sources];
    }

    /** @return array<string, mixed> */
    private function decode(RosterStream $stream, CollectionEvidence $collection): array
    {
        [, $policy, $problem, $routes, $namedFilesOnly, $generatedExcluded, $unlistableOutsideRoot, $missingBeyondRoot] = $stream->take('selection', 8);
        self::checkPolicy($policy, $problem, $routes, $unlistableOutsideRoot);
        RosterStream::count($missingBeyondRoot);
        $roots = self::roots($stream, $namedFilesOnly);
        [$addresses, $links] = $routes ? self::routes($stream, $roots) : [null, null];
        $walk = new RosterCandidates($collection, $policy, $problem);
        $walk->read($stream);
        if ($generatedExcluded !== \count($walk->generated)) {
            throw new UnexpectedValueException('Inconsistent generated count.');
        }
        $this->terminals = $walk->generated;
        [$skips, $skippedEntries] = $this->skips($stream, $walk->headers);

        return [
            ...compact('policy', 'problem', 'roots', 'addresses', 'links', 'skips', 'skippedEntries'),
            'candidates' => $walk->candidates,
            'winnerLinks' => $walk->winnerLinks,
            ...compact('namedFilesOnly', 'generatedExcluded', 'unlistableOutsideRoot', 'missingBeyondRoot'),
            ...$this->exclusions($stream),
        ];
    }

    /** @return array<string,mixed> */
    private function exclusions(RosterStream $stream): array
    {
        $namedExcluded = $stream->paths('namedExcluded');
        foreach ($namedExcluded as $name) {
            $this->claim($name, 'excluded');
        }

        return [
            'namedExcluded' => $namedExcluded,
            'missingByPaths' => $stream->paths('missingByPaths'),
            'unlistableOutside' => $stream->paths('unlistableOutside'),
            'hiddenOutsideDirectories' => $stream->paths('hiddenOutsideDirectories'),
            'removedCode' => RosterScope::removedCode($stream),
            'selectorVerdicts' => RosterSelector::read($stream),
        ];
    }

    /** @phpstan-assert bool $routes */
    private static function checkPolicy(string $policy, ?string $problem, mixed $routes, ?string $outside): void
    {
        if (!\is_bool($routes) || (!$routes && $problem === null)) {
            throw new UnexpectedValueException('Invalid selection flags.');
        }
        if ($outside !== null) {
            RosterStream::absolute($outside);
        }
        if (!\in_array($policy, ['Include', 'Exclude'], true) || !\in_array($problem, [
            null, 'unconfirmed-roots', 'changed-publication', 'changed-link', 'changed-target',
            'unreadable-header', 'missing-classification', 'missing-skip', 'unverified-skip',
            'unpublished-skip', 'changed-skip', 'changed-root-kind', 'eligible-order', 'generated-order',
            'changed-configuration', 'changed-root', 'changed-skip-order', 'changed-candidate', 'incomplete-collection',
        ], true)) {
            throw new UnexpectedValueException('Invalid selection status.');
        }
    }

    /** @return non-empty-list<array{string,string}> */
    private static function roots(RosterStream $stream, mixed $namedFilesOnly): array
    {
        $roots = [];
        $filesOnly = true;
        do {
            [, $input, $kind] = $stream->take('root', 3);
            $roots[] = [RosterStream::absolute($input), RosterStream::entryKind($kind)];
            if (\in_array($kind, ['Directory', 'DirectoryLink'], true)) {
                $filesOnly = false;
            }
        } while ($stream->at('root'));
        if ($namedFilesOnly !== $filesOnly) {
            throw new UnexpectedValueException('Inconsistent root kinds.');
        }

        return $roots;
    }

    /**
     * An address can also belong to a resolved project root or the parent
     * of a named link. Only named roots carry a link bit.
     *
     * @param list<array{string,string}> $roots
     *
     * @return array{array<string,string>, array<string,bool>}
     */
    private static function routes(RosterStream $stream, array $roots): array
    {
        $addresses = $stream->addresses();
        $links = self::rootLinks($roots, $addresses);
        foreach ($links as $input => $link) {
            if ($stream->take('link', 3) !== ['link', $input, $link]) {
                throw new UnexpectedValueException('Root links disagree.');
            }
        }

        return [$addresses, $links];
    }

    /**
     * @param list<array{string,string}> $roots
     * @param array<string,string> $addresses
     *
     * @return array<string,bool>
     */
    private static function rootLinks(array $roots, array $addresses): array
    {
        $expected = [];
        foreach ($roots as [$input, $kind]) {
            if (!isset($addresses[$input])) {
                throw new UnexpectedValueException('Missing root address.');
            }
            $expected[$input] = \in_array($kind, ['DirectoryLink', 'FileLink'], true);
        }

        return $expected;
    }

    /**
     * Keep the lexical input beside its reason. Coverage must use the
     * published walk name, even for a directory with a numeric name.
     *
     * @param list<array{string,string}> $headers
     *
     * @return array{list<array{string,string,bool,string|false}>, list<array{string,string}>}
     */
    private function skips(RosterStream $stream, array $headers): array
    {
        $skips = self::walkSkips($stream);
        $entries = [];
        foreach ($skips as [$name, $kind]) {
            $entries[] = $this->walkFailure($stream, $name, $kind);
        }
        foreach ($headers as [$input, $name]) {
            $reason = AnalysisFailureKind::UnreadableFile->value;
            if ($stream->take('skipped', 3) !== ['skipped', $input, $reason]) {
                throw new UnexpectedValueException('Invalid header failure.');
            }
            $this->claim($name, $reason);
            $entries[] = [$input, $reason];
        }

        return [$skips, $entries];
    }

    /** @return array{string,string} */
    private function walkFailure(RosterStream $stream, string $name, string $kind): array
    {
        [, $input, $code] = $stream->take('skipped', 3);
        $reason = AnalysisFailureKind::from($code);
        if ($reason !== (self::WALK_FAILURES[$kind] ?? null)) {
            throw new UnexpectedValueException('Invalid walk failure.');
        }
        $this->claim($name, $reason->value);

        return [RosterStream::absolute($input), $reason->value];
    }

    /** @return list<array{string,string,bool,string|false}> */
    private static function walkSkips(RosterStream $stream): array
    {
        $skips = [];
        while ($stream->at('skip')) {
            [, $name, $kind, $link, $target] = $stream->take('skip', 5);
            if (!\is_bool($link)) {
                throw new UnexpectedValueException('Invalid skip link.');
            }
            $skips[] = [RosterStream::relative($name), RosterStream::entryKind($kind), $link, $target === false ? false : RosterStream::absolute($target)];
        }

        return $skips;
    }

    private function claim(string $name, string $kind): void
    {
        if (isset($this->terminals[$name])) {
            throw new UnexpectedValueException('Duplicate discovery terminal.');
        }
        $this->terminals[$name] = $kind;
    }
}
