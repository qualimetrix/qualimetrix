<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentView;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\DetachedAssignments;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;

final class ViewRecords
{
    /** @return iterable<list<mixed>> */
    public static function encode(DetachedAssignments $facts, string $name): iterable
    {
        $policy = $facts->policy($name);
        $metadata = $facts->metadata($name);
        yield [
            'view', $name, $policy['coverage'], $policy['acyclic'], $policy['provenAcyclic'], $policy['refines'],
            $metadata['provisional'], \count($policy['entries']), \count($policy['allow']), \count($policy['forbidReach']),
        ];
        yield from self::declarations($policy['entries'], $facts->definitions($name));
        yield from PermissionRecords::encode($policy['allow']);
        foreach ($policy['forbidReach'] as $index => $ban) {
            yield ['forbidReach', $index, $ban['name'], $ban['from'], $ban['to'], $ban['via']];
        }
    }

    /**
     * @param list<array<string,mixed>> $entries
     * @param list<array<string,mixed>> $layers
     *
     * @return iterable<list<mixed>>
     */
    private static function declarations(array $entries, array $layers): iterable
    {
        // A static declaration occupies one slot; each template occupies a contiguous run.
        $index = 0;
        foreach ($entries as $entry) {
            yield from LayerRecords::encode($entry);
            if ($entry['template'] === false) {
                ++$index;

                continue;
            }
            $start = $index;
            while (($layers[$index]['declaration'] ?? null) === $entry['name']) {
                ++$index;
            }
            yield ['expansion', $index - $start];
            for ($i = $start; $i < $index; ++$i) {
                yield ['instance', $layers[$i]['name']];
                foreach ($layers[$i]['membership']['patterns'] as $pattern) {
                    yield ['value', $pattern];
                }
            }
        }
    }

    /**
     * @param list<ClassContext> $declarations
     *
     * @return array{string,AssignmentView}
     */
    public static function decode(AssignmentInput $input, array $declarations, int $names): array
    {
        [, $name, $coverage, $acyclic, $proven, $parent, $provisional, $count, $permissions, $bans] = $input->read('view', 9);
        $name = $input->text($name);
        AssignmentInput::same(NamedView::validName($name), true);
        $named = new NamedView($name, $input->flag($acyclic), $parent === null ? null : $input->text($parent));
        [$entries, $layers, $empty, $uncertain] = self::layers($input, $input->positive($count), $declarations);
        AssignmentInput::same($provisional, $uncertain);
        $policy = PermissionRecords::decode($input, $input->number($permissions), $entries, $named, $input->number($bans));
        AssignmentInput::same($policy->provenAcyclic, $proven);
        $view = new ViewDefinition(
            new LayerRegistry($layers),
            $policy,
            CoverageMode::from($input->text($coverage)),
            array_values($entries),
            $empty,
            named: $named,
        );

        return [$name, new AssignmentView($view, $uncertain ? [$name => true] : [], $input->work, $names)];
    }

    /**
     * @param list<ClassContext> $declarations
     *
     * @return array{array<string,LayerDefinition|TemplateLayerDefinition>,list<LayerDefinition>,list<string>,bool}
     */
    private static function layers(AssignmentInput $input, int $count, array $declarations): array
    {
        $entries = $layers = $empty = [];
        $provisional = false;
        for ($i = 0; $i < $count; ++$i) {
            [$key, $entry] = LayerRecords::decode($input);
            AssignmentInput::fresh($entries, $key);
            $entries[$key] = $entry;
            if ($entry instanceof LayerDefinition) {
                $layers[] = $entry;

                continue;
            }
            [$instances, $uncertain] = InstanceRecords::decode($input, $entry, $declarations);
            $provisional = $provisional || $uncertain;
            if ($instances === []) {
                $empty[] = $key;
            }
            foreach ($instances as $instance) {
                $layers[] = $instance;
            }
        }

        return [$entries, $layers, $empty, $provisional];
    }
}
