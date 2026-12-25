<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\RemovedCodeNamespaces;
use Qualimetrix\Analysis\Run\Discovery\Observation\SelectionFacts;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use UnexpectedValueException;

/** Preserve walk and final selector conclusions separately, without evaluating stored selectors. */
final class RosterScope
{
    /**
     * Compare the actual live judgement, including installed-writer attribution,
     * through the same projection as the fixed reader.
     *
     * @param array{selection:array<string,mixed>,scope:array<string,mixed>,...} $roster
     */
    public static function matches(SelectionFacts $facts, ProjectScopeJudgement $current, array $roster, int $maxEntries, int $maxBytes): bool
    {
        $budget = new ObservationBudget($maxEntries, $maxBytes);
        $walk = new RosterStream(self::verdicts($facts->scopeFacts->removedCode, $facts->selectorVerdicts), $budget);
        $saved = $roster['selection'];

        return $saved['removedCode'] === self::removedCode($walk)
            && $saved['selectorVerdicts'] === RosterSelector::read($walk)
            && $roster['scope'] === self::decode(new RosterStream(self::encode($current), $budget), $saved);
    }

    /** @return iterable<list<mixed>> */
    public static function encode(ProjectScopeJudgement $scope): iterable
    {
        foreach ($scope->withheldBy() as $door) {
            yield ['withheld', $door->value];
        }
        foreach ($scope->selectorDoors() as $door) {
            yield ['selector-door', $door->value];
        }
        foreach ($scope->installedConfigurationSources() as $source) {
            yield ['installed', $source];
        }
        yield from self::verdicts($scope->removedCode(), $scope->excludeSelectors());
    }

    /**
     * @param list<ExcludeSelectorVerdict> $selectors
     *
     * @return iterable<list<mixed>>
     */
    public static function verdicts(?RemovedCodeNamespaces $removed, array $selectors): iterable
    {
        yield ['removed-code', $removed?->isKnown()];
        foreach ($removed?->recordedNames() ?? [] as $name) {
            yield ['namespace', $name];
        }
        foreach ($selectors as $selector) {
            yield ['selector', $selector->display, $selector->outcome->value, $selector->phpEvidence, $selector->coveredBy, $selector->blockedAt];
            foreach ($selector->removedEntries as $entry) {
                yield ['bound', $entry];
            }
            yield from RosterSelector::writers($selector);
        }
    }

    /**
     * @param array<string,mixed> $selection
     *
     * @return array<string, mixed>
     */
    public static function decode(RosterStream $stream, array $selection): array
    {
        $withheldBy = self::doors($stream, 'withheld');
        $selectorDoors = self::doors($stream, 'selector-door');
        if ($selectorDoors !== self::selectorDoors($selection, $selectorDoors)
            || $withheldBy !== self::namespaceDoors($selection, $selectorDoors)) {
            throw new UnexpectedValueException('Inconsistent measured scope.');
        }
        $installedConfigurationSources = self::installed($stream);
        $removedCode = $selection['removedCode'] ?? false;
        if ($removedCode !== self::removedCode($stream)) {
            throw new UnexpectedValueException('Inconsistent removed namespace survey.');
        }
        $excludeSelectors = RosterSelector::measured($stream, $selection['selectorVerdicts'], $selectorDoors, $installedConfigurationSources);

        return compact('withheldBy', 'selectorDoors', 'installedConfigurationSources', 'removedCode', 'excludeSelectors');
    }

    /**
     * @param array<string,mixed> $selection
     * @param list<string> $recorded
     *
     * @return list<string>
     */
    private static function selectorDoors(array $selection, array $recorded): array
    {
        $expected = $selection['missingByPaths'] === [] ? [] : [ProjectScopeDoor::Paths->value];
        $unknown = ProjectScopeDoor::UnknownUniverse->value;
        if ($selection['unlistableOutside'] !== [] || $selection['hiddenOutsideDirectories'] !== [] || $selection['unlistableOutsideRoot'] !== null) {
            $expected[] = $unknown;
        } elseif ($expected === [] && $recorded === [$unknown]) {
            // An unmeasured source universe can also withhold judgement without a walk failure.
            $expected[] = $unknown;
        }

        return $expected;
    }

    /**
     * @param array<string,mixed> $selection
     * @param list<string> $expected
     *
     * @return list<string>
     */
    private static function namespaceDoors(array $selection, array $expected): array
    {
        if ($selection['missingBeyondRoot'] > 0) {
            $expected = array_values(array_unique([...$expected, ProjectScopeDoor::Paths->value]));
        }
        if ($selection['generatedExcluded'] > 0) {
            $expected[] = ProjectScopeDoor::Generated->value;
        }
        if (array_any($selection['selectorVerdicts'], static fn(array $row): bool => $row['phpEvidence'] !== null)) {
            $expected[] = ProjectScopeDoor::Exclude->value;
        }

        return $expected;
    }

    /** @return list<string> */
    private static function installed(RosterStream $stream): array
    {
        $sources = [];
        while ($stream->at('installed')) {
            $source = $stream->take('installed', 2)[1];
            if (!\is_string($source) || $source === '') {
                throw new UnexpectedValueException('Invalid installed source.');
            }
            $sources[] = $source;
        }

        return $sources;
    }

    /** @return list<string> */
    private static function doors(RosterStream $stream, string $tag): array
    {
        $doors = [];
        while ($stream->at($tag)) {
            $doors[] = ProjectScopeDoor::from($stream->take($tag, 2)[1])->value;
        }

        return $doors;
    }

    /** @return list<string>|false|null Known names, unknown survey, or absent survey. */
    public static function removedCode(RosterStream $stream): array|false|null
    {
        $known = $stream->take('removed-code', 2)[1];
        if ($known === null || $known === false) {
            return $known;
        }
        if ($known !== true) {
            throw new UnexpectedValueException('Invalid namespace status.');
        }

        return self::names($stream);
    }

    /** @return list<string> */
    private static function names(RosterStream $stream): array
    {
        $names = [];
        while ($stream->at('namespace')) {
            $name = $stream->take('namespace', 2)[1];
            if (!\is_string($name) || $name !== strtolower(trim($name, '\\')) || isset($names[$name])) {
                throw new UnexpectedValueException('Invalid removed namespace.');
            }
            $names[$name] = $name;
        }
        self::checkAncestors($names);

        return array_values($names);
    }

    /** @param array<array-key,string> $names */
    private static function checkAncestors(array $names): void
    {
        foreach ($names as $name) {
            $cut = strrpos($name, '\\');
            if ($cut !== false && !isset($names[substr($name, 0, $cut)])) {
                throw new UnexpectedValueException('Incomplete removed namespace tree.');
            }
        }
    }
}
