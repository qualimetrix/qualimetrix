<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ViewName;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TemplateEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentAnswers;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\AssignmentView;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDeclarations;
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
     * @return array<string,AssignmentView>
     */
    public static function all(AssignmentInput $input, array $declarations, int $names, int $count): array
    {
        $views = [];
        for ($i = 0; $i < $count; ++$i) {
            [$name, $view] = self::decode($input, $declarations, $names);
            AssignmentInput::fresh($views, $name);
            $input->work->growing(\count($views));
            $views[$name] = $view;
        }

        return $views;
    }

    /**
     * @param list<ClassContext> $declarations
     *
     * @return array{string,AssignmentView}
     */
    private static function decode(AssignmentInput $input, array $declarations, int $names): array
    {
        [, $name, $coverage, $acyclic, $proven, $parent, $provisional, $count, $permissions, $bans, $roots, $exceptions, $directions] = $input->read('view', 12);
        $named = self::identity($input, $name, $acyclic, $parent);
        [$entries, $layers, $templates, $uncertain, $absorbed] = self::bindings($input, $input->positive($count), $declarations, $provisional);
        $policy = PermissionRecords::decode($input, $input->number($permissions), $entries, $named, $input->number($bans));
        AssignmentInput::same($policy->provenAcyclic, $proven);
        $input->work->checkMemory(80 * \count($layers) + 32 * \count($entries));
        $view = new ViewDefinition(
            new LayerRegistry($layers),
            $policy,
            CoverageMode::from($input->text($coverage)),
            array_values($entries),
            $templates,
            named: $named,
            declarations: new ViewDeclarations(
                RequiredRootRecords::decode($input, $entries, $input->number($roots), $input->number($exceptions)),
                directionUses: DirectionRecords::decode($input, $input->number($directions)),
            ),
        );

        $projection = new AssignmentView($view, $uncertain ? [$view->name() => true] : [], $input->work, $names, $absorbed);
        if ($projection->policy['directionUses'] !== []) {
            PermissionRecords::verifyGrants($input, $policy, $projection->policy['directionUses']);
        }

        return [$view->name(), $projection];
    }

    /**
     * @param list<ClassContext> $declarations
     *
     * @return array{array<string,LayerDefinition|TemplateLayerDefinition>,list<LayerDefinition>,TemplateEvidence,bool,list<array{name:string,template:string,takenBy:list<string>}>|null}
     */
    private static function bindings(AssignmentInput $input, int $count, array $declarations, mixed $provisional): array
    {
        $bindings = $input->stored ? new BindingRecords($input) : null;
        [$entries, $layers, $templates, $uncertain] = self::layers($input, $count, $declarations, $bindings);
        if ($bindings !== null) {
            $uncertain = $input->flag($provisional);
            AssignmentInput::same($uncertain && !$bindings->hasInstances(), false);

            return [$entries, $layers, new TemplateEvidence($bindings->emptyTemplates()), $uncertain, $bindings->read(\count($declarations))];
        }
        AssignmentInput::same($provisional, $uncertain);
        foreach (AssignmentAnswers::absorbed($templates->absorbedBindings($input->work->checkpoint)) as $row) {
            $input->expect($row);
        }

        return [$entries, $layers, $templates, $uncertain, null];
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
     * @return array{array<string,LayerDefinition|TemplateLayerDefinition>,list<LayerDefinition>,TemplateEvidence,bool}
     */
    private static function layers(AssignmentInput $input, int $count, array $declarations, ?BindingRecords $bindings): array
    {
        $entries = $layers = [];
        $templates = new TemplateEvidence();
        $provisional = false;
        for ($i = 0; $i < $count; ++$i) {
            [$key, $entry] = LayerRecords::decode($input);
            AssignmentInput::fresh($entries, $key);
            $input->work->growing(\count($entries));
            $entries[$key] = $entry;
            if ($entry instanceof LayerDefinition) {
                $bindings?->layer($key);
                $input->work->appending(\count($layers));
                $layers[] = $entry;

                continue;
            }
            [$instances, $uncertain, $templates] = InstanceRecords::decode($input, $entry, $declarations, $layers, $templates);
            $bindings?->template($key, \count($instances));
            $provisional = $provisional || $uncertain;
            foreach ($instances as $instance) {
                $bindings?->layer($instance->name, $key);
                $input->work->appending(\count($layers));
                $layers[] = $instance;
            }
        }

        return [$entries, $layers, $templates, $provisional];
    }
}
