<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorOutcome;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use UnexpectedValueException;

final class RosterSelector
{
    /**
     * Each writer starts a separate importer chain. Origin descriptions
     * alone lose the source kind and the authored expression.
     *
     * @return iterable<list<mixed>>
     */
    public static function writers(ExcludeSelectorVerdict $selector): iterable
    {
        foreach (['writer' => $selector->sources, 'hider' => $selector->coveredBySources] as $tag => $sources) {
            foreach ($sources as $source) {
                yield [$tag];
                for ($current = $source; $current !== null; $current = $current->importer()) {
                    yield ['origin', $current->source()->value, $current->locator(), $current->authoredExpression()];
                }
            }
        }
    }

    /** @return list<array<string, mixed>> */
    public static function read(RosterStream $stream): array
    {
        $selectors = [];
        while ($stream->at('selector')) {
            $selector = self::verdict($stream);
            $display = $selector['display'];
            if (!\is_string($display) || $display === '' || isset($selectors[$display]) || $selector['sources'] === []) {
                throw new UnexpectedValueException('Invalid selector identity.');
            }
            $selectors[$display] = $selector;
        }

        return array_values($selectors);
    }

    /**
     * Check each final verdict at the original walk position and share unchanged evidence.
     *
     * @param list<array<string,mixed>> $walk
     * @param list<string> $doors
     * @param list<string> $installed
     *
     * @return list<array<string,mixed>>
     */
    public static function measured(RosterStream $stream, array $walk, array $doors, array $installed): array
    {
        $result = [];
        foreach ($walk as $row) {
            $actual = self::verdict($stream);
            $expected = self::outcome(ExcludeSelectorOutcome::from($row['outcome']), $doors, $installed, $actual['outcome']);
            if ($expected->value !== $row['outcome']) {
                $row['outcome'] = $expected->value;
                $row['coveredBy'] = null;
                $row['coveredBySources'] = [];
            }
            if ($row !== $actual) {
                throw new UnexpectedValueException('Inconsistent measured selector.');
            }
            $result[] = $row;
        }

        return $result;
    }

    /**
     * @param list<string> $doors
     * @param list<string> $installed
     */
    private static function outcome(ExcludeSelectorOutcome $kind, array $doors, array $installed, string $actual): ExcludeSelectorOutcome
    {
        return match ($kind) {
            ExcludeSelectorOutcome::InstalledWriter => throw new UnexpectedValueException('Installed writer in discovery.'),
            ExcludeSelectorOutcome::Removed, ExcludeSelectorOutcome::Unjudgeable => $kind,
            default => $doors === [] ? self::openOutcome($kind, $installed, $actual) : ExcludeSelectorOutcome::NotJudged,
        };
    }

    /** @param list<string> $installed */
    private static function openOutcome(ExcludeSelectorOutcome $kind, array $installed, string $actual): ExcludeSelectorOutcome
    {
        if ($kind === ExcludeSelectorOutcome::NotJudged) {
            throw new UnexpectedValueException('Unjudged selector in open scope.');
        }
        if ($installed !== [] && $actual === ExcludeSelectorOutcome::InstalledWriter->value
            && \in_array($kind, [ExcludeSelectorOutcome::Unmatched, ExcludeSelectorOutcome::CoveredBySameSource], true)) {
            return ExcludeSelectorOutcome::InstalledWriter;
        }

        return $kind;
    }

    /** @return array<string,mixed> */
    private static function verdict(RosterStream $stream): array
    {
        [, $display, $outcome, $phpEvidence, $coveredBy, $blockedAt] = $stream->take('selector', 6);
        $kind = ExcludeSelectorOutcome::from($outcome);
        $removedEntries = $stream->paths('bound');
        $sources = self::origins($stream, 'writer');
        $coveredBySources = self::origins($stream, 'hider');
        self::bindings($kind, $phpEvidence, $blockedAt, $removedEntries);
        self::coverage($kind, $coveredBy, $coveredBySources);

        return compact('display', 'outcome', 'phpEvidence', 'coveredBy', 'blockedAt', 'removedEntries', 'sources', 'coveredBySources');
    }

    /**
     * The project root has no relative path. The walk records a literal
     * dot only when the root itself blocked the selector.
     *
     * @param list<string> $entries
     */
    private static function bindings(ExcludeSelectorOutcome $kind, ?string $php, ?string $blocked, array $entries): void
    {
        if (($kind === ExcludeSelectorOutcome::Removed) !== ($entries !== [])
            || ($php !== null && ($entries === [] || !\in_array($php, ['php-file', 'unlistable'], true)))
            || ($kind === ExcludeSelectorOutcome::Unjudgeable) !== ($blocked !== null)) {
            throw new UnexpectedValueException('Inconsistent selector evidence.');
        }
        if ($blocked !== null && $blocked !== '.') {
            RosterStream::relative($blocked);
        }
    }

    /** @param list<mixed> $hiders */
    private static function coverage(ExcludeSelectorOutcome $kind, ?string $cover, array $hiders): void
    {
        $other = $kind === ExcludeSelectorOutcome::CoveredByOtherSource;
        if (($other || $kind === ExcludeSelectorOutcome::CoveredBySameSource) !== ($cover !== null)
            || $other !== ($hiders !== [])) {
            throw new UnexpectedValueException('Inconsistent selector coverage.');
        }
    }

    /** @return list<list<array{string, ?string, ?string}>> */
    private static function origins(RosterStream $stream, string $tag): array
    {
        $sources = [];
        while ($stream->at($tag)) {
            $stream->take($tag, 1);
            $chain = [];
            do {
                [, $source, $locator, $expression] = $stream->take('origin', 4);
                $chain[] = self::origin($source, $locator, $expression);
            } while ($stream->at('origin'));
            $sources[] = $chain;
        }

        return $sources;
    }

    /** @return array{string,?string,?string} */
    private static function origin(string $source, ?string $locator, ?string $expression): array
    {
        return [ConfigurationSource::from($source)->value, $locator, $expression];
    }
}
