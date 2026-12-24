<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowListEntry;
use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowTarget;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelectorParser;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ViewName;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use UnexpectedValueException;

/** @phpstan-import-type ReachBan from LayerPolicy */
final class PermissionRecords
{
    /** @param array<string,mixed> $entries */
    public static function decode(AssignmentInput $input, int $count, array $entries, NamedView $view, int $bans): LayerPolicy
    {
        $allow = $edges = [];
        $complete = $view->acyclic;
        for ($i = 0; $i < $count; ++$i) {
            $entry = self::entry($input, $entries);
            $name = $entry->source->originalString();
            AssignmentInput::fresh($allow, $name);
            $allow[$name] = $entry;
            foreach ($entry->targets as $target) {
                // Only unmarked exact pairs participate in the declaration-time DAG.
                $to = $target->target->originalString();
                if (!$entry->source->isExact() || !$target->target->isExact()) {
                    $complete = false;
                } elseif (!$target->allowCycle || $to === $name) {
                    $edges[$name][] = $to;
                }
            }
        }
        $policy = new LayerPolicy(array_values($allow), $complete, self::bans($input, $bans, $entries));
        if ($view->acyclic) {
            self::checkDag($edges);
        } else {
            AssignmentInput::same($policy->returnMarks, []);
        }

        return $policy;
    }

    /**
     * @param array<string,mixed> $entries
     *
     * @return list<ReachBan>
     */
    private static function bans(AssignmentInput $input, int $count, array $entries): array
    {
        $bans = [];
        for ($i = 0; $i < $count; ++$i) {
            [, $index, $name, $source, $target, $via] = $input->read('forbidReach', 5);
            AssignmentInput::same($index, $i);
            $name = $input->text($name);
            AssignmentInput::same(ViewName::valid($name), true);
            AssignmentInput::fresh($bans, $name);
            if ($via !== 'any' && $via !== 'unassigned') {
                throw new UnexpectedValueException('Invalid reach mode.');
            }
            $from = LayerSelectorParser::parse($input->text($source));
            $to = LayerSelectorParser::parse($input->text($target));
            foreach ([$from, $to] as $selector) {
                self::checkName($input, $selector, $entries);
            }
            self::checkBindings($from->captureVariableShapes(), $to->captureVariableShapes());
            $bans[$name] = compact('name', 'from', 'to', 'via');
        }

        return array_values($bans);
    }

    /** @param array<string,mixed> $entries */
    private static function entry(AssignmentInput $input, array $entries): AllowListEntry
    {
        [, $name, $size] = $input->read('allow', 2);
        $source = LayerSelectorParser::parse($input->text($name));
        self::checkName($input, $source, $entries);
        $shapes = $source->captureVariableShapes();
        $targets = $bare = [];
        $size = $input->number($size);
        for ($i = 0; $i < $size; ++$i) {
            $target = self::target($input, $shapes);
            $targets[] = $target;
            self::checkName($input, $target->target, $entries);
            AssignmentInput::same($target->allowCycle && !($source->isExact() && $target->target->isExact()), false);
            if (!$target->target->isExact()) {
                continue;
            }
            $to = $target->target->originalString();
            if ($target->relations === null && !$target->allowCrossInstance && !$target->allowCycle) {
                AssignmentInput::fresh($bare, $to);
                $bare[$to] = true;
            }
        }

        return new AllowListEntry($source, $targets);
    }

    /**
     * The name must be declared or be a possible instance of a template.
     *
     * @param array<string,mixed> $entries
     */
    private static function checkName(AssignmentInput $input, LayerSelector $selector, array $entries): void
    {
        $name = $selector->originalString();
        if (!$selector->isExact() || isset($entries[$name])) {
            return;
        }
        foreach (array_keys($entries) as $declared) {
            $input->compilation($declared);
        }
        AssignmentInput::same(CapturePattern::templatesFor($name, array_keys($entries)) !== [], true);
    }

    /** @param array<string,bool> $shapes */
    private static function target(AssignmentInput $input, array $shapes): AllowTarget
    {
        [, $name, $cross, $cycle, $size] = $input->read('target', 4);
        $target = LayerSelectorParser::parse($input->text($name));
        self::checkBindings($shapes, $target->captureVariableShapes());

        return new AllowTarget($target, $size === null ? null : self::relations($input, $size), $input->flag($cross), $input->flag($cycle));
    }

    /**
     * @param array<string,bool> $source
     * @param array<string,bool> $target
     */
    private static function checkBindings(array $source, array $target): void
    {
        foreach ($target as $key => $shape) {
            AssignmentInput::same($source[$key] ?? null, $shape);
        }
    }

    /** @return list<DependencyType> */
    private static function relations(AssignmentInput $input, mixed $count): array
    {
        $names = $input->strings($input->positive($count));
        AssignmentInput::same($names, array_unique($names));

        return array_map(DependencyType::from(...), $names);
    }

    /** @param array<string,list<string>> $edges */
    private static function checkDag(array $edges): void
    {
        $degrees = array_fill_keys(array_keys($edges), 0);
        foreach ($edges as $targets) {
            foreach ($targets as $target) {
                $degrees[$target] = ($degrees[$target] ?? 0) + 1;
            }
        }
        $ready = array_keys($degrees, 0, true);
        while ($ready !== []) {
            $source = array_pop($ready);
            unset($degrees[$source]);
            foreach ($edges[$source] ?? [] as $target) {
                if (--$degrees[$target] === 0) {
                    $ready[] = $target;
                }
            }
        }
        AssignmentInput::same($degrees, []);
    }
}
