<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

final readonly class ContextRecords
{
    public function __construct(public ClassContext $context) {}

    /** @return array{array<string,ClassContext|null>,array<string,true>,list<ClassContext>} */
    public static function observed(AssignmentInput $input, int $names, int $views, int $points): array
    {
        $contexts = $ends = $seen = $declarations = [];
        for ($i = 0; $i < $names; ++$i) {
            [$name, $edge] = self::identity($input, $seen);
            $context = $views > 0 || ($points > 0 && !$edge) ? self::decode($input, $name, $views) : null;
            if ($edge) {
                $input->work->growing(\count($ends));
                $ends[$name] = true;
            } elseif ($context !== null) {
                self::declaration($input, $declarations, $context);
            }
            $input->work->growing(\count($contexts));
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
        $input->work->growing(\count($seen));
        $seen[$identity] = true;

        return [$name, $input->flag($edge)];
    }

    /** @param list<ClassContext> $declarations */
    private static function declaration(AssignmentInput $input, array &$declarations, ClassContext $context): void
    {
        // Builtin edge ends have declaration facts but never witness a template.
        AssignmentInput::same($context->declarationAnalysed, true);
        $input->work->reserve(1);
        $input->work->appending(\count($declarations));
        $declarations[] = $context;
    }

    private static function decode(AssignmentInput $input, string $name, int $views): ClassContext
    {
        $row = $input->read('context', 9);
        $fqn = $input->text($row[1]);
        AssignmentInput::same($fqn, PhpBuiltinClassRegistry::canonicalName($name) ?? $name);
        [$attributes, $interfaces, $parents, $parentCuts, $interfaceCuts, $members] = $input->lists(\array_slice($row, 4));
        $cuts = \count($parentCuts) + \count($interfaceCuts);
        $input->work->reserve($cuts, $views);
        $input->work->context($fqn, $cuts, \count($parents) + \count($interfaces), \count($attributes) + \count($members));
        self::uniqueAncestry($parents, $interfaces, $parentCuts, $interfaceCuts);
        $position = strrpos($fqn, '\\');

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

    /** @param list<string> ...$lists */
    private static function uniqueAncestry(array ...$lists): void
    {
        foreach ($lists as $list) {
            AssignmentInput::same($list, array_unique($list));
        }
    }

    /** @return list<string> */
    public function chainStops(AssignmentInput $input): array
    {
        $cuts = $this->context->ancestryCuts;
        $input->work->checkMemory(144 * (\count($cuts['parentChain']) + \count($cuts['interfaces'])));
        $types = $this->context->chainStopsAt();
        foreach ($types as $type) {
            $input->expect(['chainStopsAt', $type]);
        }

        return $types;
    }
}
