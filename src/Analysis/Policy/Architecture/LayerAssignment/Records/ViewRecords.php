<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ViewName;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentView;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;

/**
 * Restore a view in declaration order. A template consumes its own expansion
 * records before the next declaration. Only after the full set of layer names
 * is known can permission selectors and reach bans be checked.
 */
final class ViewRecords
{
    /**
     * @param list<ClassContext> $declarations
     *
     * @return array{string,AssignmentView}
     */
    public static function decode(AssignmentInput $input, array $declarations, int $names): array
    {
        [, $name, $coverage, $acyclic, $proven, $parent, $provisional, $count, $permissions, $bans] = $input->read('view', 9);
        $named = self::identity($input, $name, $acyclic, $parent);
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

        return [$view->name(), new AssignmentView($view, $uncertain ? [$view->name() => true] : [], $input->work, $names)];
    }

    private static function identity(AssignmentInput $input, mixed $name, mixed $acyclic, mixed $parent): NamedView
    {
        $name = $input->text($name);
        AssignmentInput::same(ViewName::valid($name), true);

        return new NamedView($name, $input->flag($acyclic), $parent === null ? null : $input->text($parent));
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
            array_push($layers, ...$instances);
        }

        return [$entries, $layers, $empty, $provisional];
    }
}
