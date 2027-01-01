<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowAliasExpander;
use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowListEntry;
use Qualimetrix\Analysis\Policy\Architecture\Allow\AllowTarget;
use Qualimetrix\Analysis\Policy\Architecture\Allow\DirectionGrants;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelectorParser;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ViewName;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use RuntimeException;
use UnexpectedValueException;

/** @phpstan-import-type ReachBan from LayerPolicy */
final class PermissionRecords
{
    /**
     * AssignmentDirections has charged each selector against every selected pair.
     * Permission decoding already verified possible template names, including
     * literal instances with no witnesses in this expansion.
     *
     * @param non-empty-list<array{from:string,to:string,roots:non-empty-list<string>,reserve?:string}> $uses
     */
    public static function verifyGrants(AssignmentInput $input, LayerPolicy $policy, array $uses): void
    {
        [$grants, $longest] = self::index($input, $policy);
        foreach ($uses as $use) {
            $input->work->checkMemory(4096 + 64 * ($longest + \strlen($use['from']) + \strlen($use['to'])));
            try {
                $grant = $grants->unique($use['from'], $use['to']);
            } catch (RuntimeException) {
                throw new UnexpectedValueException('Invalid direction selector.');
            }
            AssignmentInput::same($grant !== null, true);
        }
    }

    /** @return array{DirectionGrants, int} */
    private static function index(AssignmentInput $input, LayerPolicy $policy): array
    {
        $grants = new DirectionGrants();
        $size = $longest = 0;
        foreach ($policy->entries() as $entry) {
            foreach ($entry->targets as $target) {
                // Either the exact source table, its target table or the pattern list may double.
                $input->work->checkMemory(2048 + 80 * $size++);
                $grants->add($entry->source, $target);
                $longest = max($longest, \strlen($entry->source->originalString()) + \strlen($target->target->originalString()));
            }
        }

        return [$grants, $longest];
    }

    /** @param array<string,mixed> $entries */
    public static function decode(AssignmentInput $input, int $count, array $entries, NamedView $view, int $bans): LayerPolicy
    {
        $allow = $edges = [];
        $marks = 0;
        $complete = $view->acyclic;
        for ($i = 0; $i < $count; ++$i) {
            $entry = self::entry($input, $entries);
            $name = $entry->source->originalString();
            AssignmentInput::fresh($allow, $name);
            $input->work->growing(\count($allow));
            $allow[$name] = $entry;
            [$targets, $exact, $marked] = self::directions($entry, $input);
            $marks += $marked;
            $complete = $complete && $exact;
            if ($targets !== []) {
                $input->work->growing(\count($edges));
                $edges[$name] = $targets;
            }
        }
        $reach = self::bans($input, $bans, $entries);
        $input->work->checkMemory(32 * \count($allow) + 256 * $marks);
        $policy = new LayerPolicy(array_values($allow), $complete, $reach);
        if ($view->acyclic) {
            self::checkDag($edges, $input);
        } else {
            AssignmentInput::same($policy->returnMarks, []);
        }

        return $policy;
    }

    /**
     * Only unmarked exact pairs and self-loops participate in the declaration-time DAG.
     *
     * @return array{list<string>,bool,int}
     */
    private static function directions(AllowListEntry $entry, AssignmentInput $input): array
    {
        $targets = [];
        $exact = true;
        $marked = 0;
        foreach ($entry->targets as $target) {
            $marked += (int) $target->allowCycle;
            $to = $target->target->originalString();
            if (!$entry->source->isExact() || !$target->target->isExact()) {
                $exact = false;
            } elseif (!$target->allowCycle || $to === $entry->source->originalString()) {
                $input->work->appending(\count($targets));
                $targets[] = $to;
            }
        }

        return [$targets, $exact, $marked];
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
            $input->work->growing(\count($bans));
            $bans[$name] = compact('name', 'from', 'to', 'via');
        }

        $input->work->checkMemory(32 * \count($bans));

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
            $input->work->appending(\count($targets));
            $targets[] = $target;
            self::checkName($input, $target->target, $entries);
            AssignmentInput::same($target->allowCycle && !($source->isExact() && $target->target->isExact()), false);
            if (!$target->target->isExact()) {
                continue;
            }
            $to = $target->target->originalString();
            if ($target->relations === null && !$target->allowCrossInstance && !$target->allowCycle) {
                AssignmentInput::fresh($bare, $to);
                $input->work->growing(\count($bare));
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
        foreach ($entries as $declared => $_) {
            $input->compilation($declared);
        }
        $input->work->checkMemory(64 * \count($entries));
        AssignmentInput::same(CapturePattern::templatesFor($name, array_keys($entries)) !== [], true);
    }

    /** @param array<string,bool> $shapes */
    private static function target(AssignmentInput $input, array $shapes): AllowTarget
    {
        [, $name, $cross, $cycle, $size] = $input->read('target', 4);
        $target = LayerSelectorParser::parse($input->text($name));
        self::checkBindings($shapes, $target->captureVariableShapes());

        $relations = $size === null ? null : AllowAliasExpander::directValues(self::relations($input, $size));

        return new AllowTarget($target, $relations, $input->flag($cross), $input->flag($cycle));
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

    /** @return list<string> */
    private static function relations(AssignmentInput $input, mixed $count): array
    {
        $names = $input->strings($input->positive($count));
        $input->work->checkMemory(112 * \count($names));
        AssignmentInput::same($names, array_unique($names));

        return $names;
    }

    /**
     * @param array<string,list<string>> $edges
     *
     * @return array<string,int>
     */
    private static function incoming(array $edges, AssignmentInput $input): array
    {
        $input->work->checkMemory(112 * \count($edges));
        $degrees = array_fill_keys(array_keys($edges), 0);
        foreach ($edges as $targets) {
            foreach ($targets as $target) {
                $input->work->growing(\count($degrees));
                $degrees[$target] = ($degrees[$target] ?? 0) + 1;
            }
        }

        return $degrees;
    }

    /** @param array<string,list<string>> $edges */
    private static function checkDag(array $edges, AssignmentInput $input): void
    {
        $degrees = self::incoming($edges, $input);
        $input->work->checkMemory(32 * \count($degrees));
        $ready = array_keys($degrees, 0, true);
        while ($ready !== []) {
            $source = array_pop($ready);
            unset($degrees[$source]);
            foreach ($edges[$source] ?? [] as $target) {
                if (--$degrees[$target] === 0) {
                    $input->work->appending(\count($ready));
                    $ready[] = $target;
                }
            }
        }
        AssignmentInput::same($degrees, []);
    }
}
