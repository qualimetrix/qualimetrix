<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerInstantiator;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TemplateEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TupleExtractor;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;

final class InstanceRecords
{
    /**
     * @param list<ClassContext> $declarations
     * @param list<LayerDefinition> $earlier Layers restored before this template.
     *
     * @return array{list<LayerDefinition>,bool,TemplateEvidence}
     */
    public static function decode(AssignmentInput $input, TemplateLayerDefinition $entry, array $declarations, array $earlier, TemplateEvidence $templates): array
    {
        $count = $input->number($input->read('expansion', 1)[1]);
        AssignmentInput::same($count <= \count($declarations), true);
        if ($input->stored) {
            $layers = [];
            for ($i = 0; $i < $count; ++$i) {
                $input->work->appending($i);
                $layers[] = LayerRecords::instance($input, $entry);
            }

            return [$layers, false, $templates];
        }
        $result = (new TupleExtractor())->collectContexts(
            $entry,
            $declarations,
            \count($declarations),
            new ExpansionWork($input->work),
            static function (string $template, int $ordinal) use ($count): void {
                AssignmentInput::same($ordinal <= $count, true);
            },
            $earlier,
        );
        AssignmentInput::same(\count($result['tuples']), $count);

        return [
            self::instances($input, $entry, $result['tuples']),
            $result['hasProvisionalTuples'],
            $templates->with($entry->nameTemplate, $result, $input->work->checkpoint),
        ];
    }

    /**
     * @param list<array<string,string>> $tuples
     *
     * @return list<LayerDefinition>
     */
    private static function instances(AssignmentInput $input, TemplateLayerDefinition $entry, array $tuples): array
    {
        $layers = [];
        $instantiator = new LayerInstantiator();
        foreach ($tuples as $tuple) {
            $input->work->checkpoint?->__invoke(self::instanceBytes($entry, $tuple));
            $layer = $instantiator->instantiate($entry, $tuple, null);
            LayerRecords::checkInstance($input, $layer);
            $input->work->appending(\count($layers));
            $layers[] = $layer;
        }

        return $layers;
    }

    /**
     * The extractor already admitted the substitutions as work. Instantiation keeps
     * all expanded strings and compiled exposures alive before reading another record.
     *
     * @param array<string,string> $tuple
     */
    private static function instanceBytes(TemplateLayerDefinition $entry, array $tuple): int
    {
        $longest = max([0, ...array_map(strlen(...), $tuple)]);
        $size = \strlen($entry->nameTemplate) + $longest * substr_count($entry->nameTemplate, '{');
        foreach ([$entry->membership->patterns, $entry->membership->exclude->patterns ?? []] as $patterns) {
            foreach ($patterns as $pattern) {
                $size += 72 + \strlen($pattern) + $longest * substr_count($pattern, '{');
            }
        }
        foreach ($entry->exposedPatterns ?? [] as $pattern) {
            $size += 512 + 13 * (\strlen($pattern) + $longest * substr_count($pattern, '{'));
        }

        return $size;
    }
}
