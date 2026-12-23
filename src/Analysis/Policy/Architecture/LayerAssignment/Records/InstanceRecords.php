<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\ExpansionWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\LayerInstantiator;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;

/** Validate only the recorded instances. Never discover additional layers or decide provisional status. */
final class InstanceRecords
{
    /**
     * @param array<string,ClassContext|null> $contexts
     *
     * @return list<LayerDefinition>
     */
    public static function decode(AssignmentInput $input, TemplateLayerDefinition $entry, array $contexts): array
    {
        $pending = self::pending($input, \count($entry->membership->patterns), \count($contexts));
        if ($pending === []) {
            return [];
        }
        $order = array_keys($pending);
        $instances = [];
        foreach (self::witnesses($entry, $contexts, new ExpansionWork($input->work)) as $name => [$context, $tuple]) {
            if (!isset($pending[$name])) {
                continue;
            }
            $layer = (new LayerInstantiator())->instantiate($entry, $tuple, null);
            if (!self::supports($layer, $context, $pending[$name])) {
                continue;
            }
            $instances[$name] = [$layer, $tuple];
            unset($pending[$name]);
            if ($pending === []) {
                break;
            }
        }
        AssignmentInput::same($pending, []);
        // Witness order follows the graph; concrete layers follow the sorted tuple order.
        $layers = [];
        $previous = [];
        foreach ($order as $name) {
            [$layer, $tuple] = $instances[$name];
            if ($previous !== []) {
                AssignmentInput::same(self::ordered($entry->variables, $previous, $tuple), true);
            }
            $previous = $tuple;
            $layers[] = $layer;
        }

        return $layers;
    }

    /** @return array<string,list<string>> */
    private static function pending(AssignmentInput $input, int $patterns, int $contexts): array
    {
        $count = $input->number($input->read('expansion', 1)[1]);
        AssignmentInput::same($count <= $contexts, true);
        $pending = [];
        for ($i = 0; $i < $count; ++$i) {
            $name = $input->text($input->read('instance', 1)[1]);
            AssignmentInput::fresh($pending, $name);
            $pending[$name] = $input->strings($patterns);
        }

        return $pending;
    }

    /** @param list<string> $patterns */
    private static function supports(LayerDefinition $layer, ClassContext $context, array $patterns): bool
    {
        if ($layer->patterns() !== $patterns) {
            return false;
        }
        $answer = $layer->matches($context);

        return $answer->matched || $answer->undecided;
    }

    /**
     * @param array<string,ClassContext|null> $contexts
     *
     * @return iterable<string,array{ClassContext,array<string,string>}>
     */
    private static function witnesses(TemplateLayerDefinition $entry, array $contexts, ExpansionWork $work): iterable
    {
        $work->template($entry, \count($contexts));
        $patterns = array_map(CapturePattern::compile(...), $entry->membership->patterns);
        foreach ($contexts as $context) {
            if ($context?->declarationAnalysed !== true) {
                continue;
            }
            $work->witness($entry, $context->fqn);
            $tuple = self::bindings($patterns, $entry->membership->mode, $context->fqn);
            if (\count($tuple) === \count($entry->variables)) {
                $work->tuple($entry, $tuple);
                yield CapturePattern::applySubstitution($entry->nameTemplate, $tuple) => [$context, $tuple];
            }
        }
    }

    /**
     * @param list<CapturePattern> $patterns
     *
     * @return array<string,string>
     */
    private static function bindings(array $patterns, MatchMode $mode, string $fqn): array
    {
        $bindings = [];
        foreach ($patterns as $pattern) {
            $values = $pattern->match($fqn);
            if ($mode === MatchMode::Any) {
                if ($values !== null) {
                    return $values;
                }

                continue;
            }
            if ($values === null || array_any($values, static fn(string $value, string $key): bool => ($bindings[$key] ?? $value) !== $value)) {
                return [];
            }
            $bindings += $values;
        }

        return $bindings;
    }

    /**
     * @param list<string> $variables
     * @param array<string,string> $left
     * @param array<string,string> $right
     */
    private static function ordered(array $variables, array $left, array $right): bool
    {
        foreach ($variables as $key) {
            if ($left[$key] !== $right[$key]) {
                return strcmp($left[$key], $right[$key]) < 0;
            }
        }

        return false;
    }
}
