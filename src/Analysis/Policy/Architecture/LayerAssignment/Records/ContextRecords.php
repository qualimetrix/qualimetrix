<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

final class ContextRecords
{
    /**
     * @param array<string,mixed> $context
     *
     * @return iterable<list<mixed>>
     */
    public static function encode(array $context): iterable
    {
        $lists = [
            $context['attributeFqns'], $context['interfaces'], $context['parentClasses'],
            $context['ancestryCuts']['parentChain'], $context['ancestryCuts']['interfaces'], $context['memberAttributeFqns'],
        ];
        yield ['context', $context['fqn'], $context['implicitStringableKnown'], $context['declarationAnalysed'], ...array_map(\count(...), $lists)];
        foreach ($lists as $list) {
            foreach ($list as $value) {
                yield ['value', $value];
            }
        }
    }

    /** @return array{array<string,ClassContext|null>,array<string,true>,list<ClassContext>} */
    public static function observed(AssignmentInput $input, int $names, int $views, int $points): array
    {
        $contexts = $ends = $seen = $declarations = [];
        for ($i = 0; $i < $names; ++$i) {
            [$name, $edge] = self::identity($input, $seen);
            $context = $views > 0 || ($points > 0 && !$edge) ? self::decode($input, $name, $views) : null;
            if ($edge) {
                $ends[$name] = true;
            } elseif ($context !== null) {
                // Builtin edge ends have declaration facts but never witness a template.
                AssignmentInput::same($context->declarationAnalysed, true);
                $input->work->reserve(1);
                $declarations[] = $context;
            }
            $contexts[$name] = $context;
        }

        return [$contexts, $ends, $declarations];
    }

    /**
     * @param array<string,true> $seen
     *
     * @return array{string,bool}
     */
    private static function identity(AssignmentInput $input, array &$seen): array
    {
        [, $name, $edge] = $input->read('observed', 2);
        $name = $input->text($name);
        // Fold for uniqueness only. Answers use the recorded spelling, even with no views.
        $identity = ClassNameSpelling::fold($name);
        AssignmentInput::fresh($seen, $identity);
        AssignmentInput::same($name, trim($name, '\\'));
        AssignmentInput::same(is_numeric($name), false);
        $seen[$identity] = true;

        return [$name, $input->flag($edge)];
    }

    private static function decode(AssignmentInput $input, string $name, int $views): ClassContext
    {
        $row = $input->read('context', 9);
        $fqn = $input->text($row[1]);
        AssignmentInput::same($fqn, PhpBuiltinClassRegistry::canonicalName($name) ?? $name);
        $position = strrpos($fqn, '\\');
        [$attributes, $interfaces, $parents, $parentCuts, $interfaceCuts, $members] = $input->lists(\array_slice($row, 4));
        $cuts = \count($parentCuts) + \count($interfaceCuts);
        $input->work->reserve($cuts, $views);
        $input->work->context($fqn, $cuts, \count($parents) + \count($interfaces), \count($attributes) + \count($members));
        foreach ([$parents, $interfaces, $parentCuts, $interfaceCuts] as $list) {
            AssignmentInput::same($list, array_unique($list));
        }

        return new ClassContext(
            $fqn,
            $position === false ? $fqn : substr($fqn, $position + 1),
            $attributes,
            $interfaces,
            $parents,
            ancestryCuts: ['parentChain' => $parentCuts, 'interfaces' => $interfaceCuts],
            memberAttributeFqns: $members,
            implicitStringableKnown: $input->flag($row[2]),
            declarationAnalysed: $input->flag($row[3]),
        );
    }
}
