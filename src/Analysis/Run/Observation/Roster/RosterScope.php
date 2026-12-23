<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Roster;

use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ExcludeSelectorVerdict;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeDoor;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\RemovedCodeNamespaces;
use UnexpectedValueException;

/** Preserve walk and final selector conclusions separately, without evaluating stored selectors. */
final class RosterScope
{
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

    /** @return array<string, mixed> */
    public static function decode(RosterStream $stream): array
    {
        $withheldBy = self::doors($stream, 'withheld');
        $selectorDoors = self::doors($stream, 'selector-door');
        $installedConfigurationSources = self::installed($stream);
        $removedCode = self::removedCode($stream);
        $excludeSelectors = RosterSelector::read($stream);
        if ($removedCode === null) {
            throw new UnexpectedValueException('Missing scope namespace status.');
        }

        return compact('withheldBy', 'selectorDoors', 'installedConfigurationSources', 'removedCode', 'excludeSelectors');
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
            $door = ProjectScopeDoor::from($stream->take($tag, 2)[1]);
            if (\in_array($door->value, $doors, true)
                || ($tag === 'selector-door' && !\in_array($door, [ProjectScopeDoor::Paths, ProjectScopeDoor::UnknownUniverse], true))) {
                throw new UnexpectedValueException('Invalid scope door.');
            }
            $doors[] = $door->value;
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
