<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Observation;

use InvalidArgumentException;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterScope;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterSelection;
use Qualimetrix\Analysis\Run\Observation\Roster\RosterStream;
use Qualimetrix\Core\SourceText\SourceBytes;
use SensitiveParameter;
use TypeError;
use UnexpectedValueException;
use ValueError;

/**
 * Private snapshot facts. Only coverage uses published paths. Never publish roots, selection or scope.
 *
 * @phpstan-type Failure array{string,value-of<AnalysisFailureKind>}
 * @phpstan-type Coverage array{analyzedFiles:list<string>,generatedExcludedFiles:list<string>,excluded:list<string>,failures:list<Failure>}
 * @phpstan-type Projection array{outcomes:list<SourceOutcome>,measuredFiles:array<string,true>,roots:list<array{string,string}>,analyzedFiles:list<string>,generatedExcludedFiles:list<string>,excluded:list<string>,failures:list<Failure>,declarationLines:array<string,int>,reusable:bool,retries:int,removedPaths:list<string>,inspectionFailures:list<string>,selection:array<string,mixed>,scope:array<string,mixed>}
 */
final class RosterRecords
{
    /** @return iterable<list<mixed>> */
    public static function encode(SourceRoster $roster): iterable
    {
        $count = 0;
        foreach (self::rows($roster) as $row) {
            ++$count;
            yield $row;
        }
        yield ['end-roster', $count];
    }

    /** @return iterable<list<mixed>> */
    private static function rows(SourceRoster $roster): iterable
    {
        yield ['roster', \count($roster->evidence['outcomes']), $roster->retries, $roster->reusable];
        foreach ($roster->evidence['removedPaths'] as $path) {
            yield ['retry', $path];
        }
        foreach ($roster->evidence['inspectionFailures'] as $path) {
            yield ['inspection', $path];
        }
        yield from RosterSelection::encode($roster->selection);
        yield from RosterScope::encode($roster->scope);
        foreach (['analyzedFiles', 'generatedExcludedFiles', 'excluded'] as $tag) {
            foreach ($roster->coverage[$tag] as $path) {
                yield [$tag, $path->value()];
            }
        }
        foreach ($roster->coverage['failures'] as $failure) {
            yield ['failure', ...$failure];
        }
        foreach ($roster->declarationLines as $key => $line) {
            yield ['site', $key, $line];
        }
    }

    /**
     * Failures are [published path, code]. The caller joins declaration keys to graph declarations.
     *
     * @param iterable<mixed> $records
     * @param list<SourceOutcome> $outcomes
     *
     * @throws UnexpectedValueException
     *
     * @return Projection
     */
    public static function decode(#[SensitiveParameter] iterable $records, #[SensitiveParameter] array $outcomes, int $maxEntries, int $maxBytes): array
    {
        $budget = new ObservationBudget($maxEntries, $maxBytes);
        try {
            return self::restore(new RosterStream($records, $budget), $outcomes, $budget);
        } catch (TypeError|ValueError|InvalidArgumentException|UnexpectedValueException) {
            throw new UnexpectedValueException('Invalid roster records.');
        }
    }

    /**
     * @param list<SourceOutcome> $outcomes
     *
     * @return Projection
     */
    private static function restore(RosterStream $stream, array $outcomes, ObservationBudget $budget): array
    {
        [, $count, $retries, $reusable] = $stream->take('roster', 4);
        $removedPaths = $stream->paths('retry');
        $inspectionFailures = $stream->paths('inspection');
        if ($count !== \count($outcomes) || !array_is_list($outcomes) || $retries !== \count($removedPaths)) {
            throw new UnexpectedValueException('Invalid collection counts.');
        }
        [$selection, $terminals, $sources] = RosterSelection::read($stream, $budget, $outcomes, $removedPaths, $inspectionFailures);
        $scope = RosterScope::decode($stream, $selection);
        $eligible = $selection['problem'] === null && $selection['addresses'] !== null && $retries === 0 && $inspectionFailures === [];
        if ($reusable !== $eligible) {
            throw new UnexpectedValueException('Inconsistent reuse status.');
        }
        $coverage = self::coverage($stream, $terminals);
        $declarationLines = self::sites($stream, $sources);
        $stream->finish();

        return [
            'outcomes' => $outcomes,
            'measuredFiles' => $sources,
            'roots' => $selection['roots'],
            ...$coverage,
            ...compact('declarationLines', 'reusable', 'retries', 'removedPaths', 'inspectionFailures', 'selection', 'scope'),
        ];
    }

    /**
     * @param array<string,string> $expected
     *
     * @return Coverage
     */
    private static function coverage(RosterStream $stream, array $expected): array
    {
        $analyzedFiles = $stream->paths('analyzedFiles');
        $generatedExcludedFiles = $stream->paths('generatedExcludedFiles');
        $excluded = $stream->paths('excluded');
        foreach (['analyzed' => $analyzedFiles, 'generated' => $generatedExcludedFiles, 'excluded' => $excluded] as $kind => $names) {
            $previous = null;
            foreach ($names as $name) {
                self::terminal($expected, $previous, $name, $kind);
                $previous = $name;
            }
        }
        $failures = [];
        $previous = null;
        while ($stream->at('failure')) {
            [, $name, $code] = $stream->take('failure', 3);
            $name = RosterStream::relative($name);
            $code = AnalysisFailureKind::from($code)->value;
            self::terminal($expected, $previous, $name, $code);
            $failures[] = [$name, $code];
            $previous = $name;
        }
        if ($expected !== []) {
            throw new UnexpectedValueException('Missing terminal.');
        }

        return compact('analyzedFiles', 'generatedExcludedFiles', 'excluded', 'failures');
    }

    /** @param array<string,string> $expected */
    private static function terminal(array &$expected, ?string $previous, string $name, string $kind): void
    {
        if (($expected[$name] ?? null) !== $kind || ($previous !== null && strcmp($previous, $name) >= 0)) {
            throw new UnexpectedValueException('Inconsistent coverage.');
        }
        unset($expected[$name]);
    }

    /**
     * @param array<string,true> $sources
     *
     * @return array<string,int>
     */
    private static function sites(RosterStream $stream, array $sources): array
    {
        $lines = [];
        while ($stream->at('site')) {
            [, $key, $line] = $stream->take('site', 3);
            if (!\is_int($line) || $line < 1 || !\is_string($key) || isset($lines[$key])
                || !isset($sources[self::source($key)])) {
                throw new UnexpectedValueException('Invalid declaration site.');
            }
            $lines[$key] = $line;
        }

        return $lines;
    }

    private static function source(string $key): string
    {
        if (preg_match('/\Adeclaration:class:[^@]+@([^#]+)(?:#([1-9][0-9]*))?\z/', $key, $parts) !== 1
            || (isset($parts[2]) && (string) (int) $parts[2] !== $parts[2])) {
            throw new UnexpectedValueException('Invalid class declaration.');
        }
        $path = rawurldecode($parts[1]);
        if (SourceBytes::escape($path, '#') !== $parts[1]) {
            throw new UnexpectedValueException('Invalid declaration path.');
        }

        return $path;
    }
}
