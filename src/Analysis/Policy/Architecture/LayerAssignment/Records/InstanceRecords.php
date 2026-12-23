<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerInstantiator;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TupleExtractor;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;

final class InstanceRecords
{
    /**
     * @param list<array<string,mixed>> $layers
     *
     * @return iterable<list<mixed>>
     */
    public static function encode(array $layers, int $start, int $end): iterable
    {
        yield ['expansion', $end - $start];
        for ($i = $start; $i < $end; ++$i) {
            yield ['instance', $layers[$i]['name']];
            foreach ($layers[$i]['membership']['patterns'] as $pattern) {
                yield ['value', $pattern];
            }
        }
    }

    /**
     * @param list<ClassContext> $declarations
     *
     * @return array{list<LayerDefinition>,bool}
     */
    public static function decode(AssignmentInput $input, TemplateLayerDefinition $entry, array $declarations): array
    {
        $count = $input->number($input->read('expansion', 1)[1]);
        AssignmentInput::same($count <= \count($declarations), true);
        $result = (new TupleExtractor())->collectContexts(
            $entry,
            $declarations,
            \count($declarations),
            new ExpansionWork($input->work),
            static function (string $template, int $ordinal) use ($count): void {
                AssignmentInput::same($ordinal <= $count, true);
            },
        );
        AssignmentInput::same(\count($result['tuples']), $count);

        return [self::instances($input, $entry, $result['tuples']), $result['hasProvisionalTuples']];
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
            $layer = $instantiator->instantiate($entry, $tuple, null);
            $input->expect(['instance', $layer->name]);
            foreach ($layer->patterns() as $pattern) {
                $input->expect(['value', $pattern]);
            }
            $layers[] = $layer;
        }

        return $layers;
    }
}
