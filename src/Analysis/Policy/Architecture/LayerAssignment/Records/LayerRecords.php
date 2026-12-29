<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\Encapsulation;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerLifecycle;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use UnexpectedValueException;

final class LayerRecords
{
    /** @return array{string,LayerDefinition|TemplateLayerDefinition} */
    public static function decode(AssignmentInput $input): array
    {
        [, $name, $inputTemplate, $lifecycle, $negative, $exposures, $mode] = $input->read('entry', 6);
        $encapsulation = Encapsulation::from($input->text($mode));
        $name = $input->text($name);
        AssignmentInput::same(TemplateLayerDefinition::containsCaptureVariable($name), $inputTemplate);
        $membership = MembershipRecords::decode($input, $negative, $name);
        $exposes = self::exposure($input, $exposures);
        if ($inputTemplate === true) {
            AssignmentInput::same($lifecycle, null);
            $input->compilation($name);
            $input->work->checkpoint?->__invoke(self::templateBytes($name, $membership, $exposes));
            MembershipRecords::templateCriteria($membership);

            return [$name, new TemplateLayerDefinition($name, $membership, $exposes, $encapsulation)];
        }
        $states = array_column(LayerLifecycle::cases(), null, 'name');
        $state = $states[$input->text($lifecycle)] ?? throw new UnexpectedValueException('Invalid layer lifecycle.');

        return [$name, new LayerDefinition($name, $membership, $state, exposedPatterns: $exposes, encapsulation: $encapsulation)];
    }

    public static function instance(AssignmentInput $input, TemplateLayerDefinition $entry): LayerDefinition
    {
        $name = $input->text($input->read('instance', 1)[1]);
        $exposures = $entry->exposedPatterns === null ? null : \count($entry->exposedPatterns);

        return LayerDefinition::expanded(
            $name,
            MembershipRecords::instance($input, $entry->membership),
            $entry->nameTemplate,
            self::exposure($input, $exposures),
            $entry->encapsulation,
        );
    }

    public static function checkInstance(AssignmentInput $input, LayerDefinition $layer): void
    {
        $input->expect(['instance', $layer->name]);
        foreach ([$layer->patterns(), $layer->membership->exclude->patterns ?? [], $layer->exposes() ?? []] as $patterns) {
            foreach ($patterns as $pattern) {
                $value = \is_string($pattern) ? $pattern : $pattern->rawPattern;
                $input->compilation($value);
                $input->expect(['value', $value]);
            }
        }
    }

    /** @return list<string>|null */
    private static function exposure(AssignmentInput $input, mixed $count): ?array
    {
        if ($count === null) {
            return null;
        }
        $patterns = $input->strings($count);
        $bytes = 0;
        foreach ($patterns as $pattern) {
            $input->compilation($pattern);
            $bytes += 512 + 12 * \strlen($pattern);
        }
        $input->work->checkMemory($bytes);

        return $patterns;
    }

    /** @param list<string>|null $exposes */
    private static function templateBytes(string $name, MembershipSpec $spec, ?array $exposes): int
    {
        // Even an empty expansion collects variables across every pattern. Allow
        // two keyed sets, four packed lists and string headers per occurrence.
        return self::variableBytes([$name]) + self::variableBytes($spec->patterns)
            + self::variableBytes($spec->exclude->patterns ?? []) + self::variableBytes($exposes ?? []);
    }

    /** @param list<string> $patterns */
    private static function variableBytes(array $patterns): int
    {
        $bytes = 0;
        foreach ($patterns as $pattern) {
            $bytes += 320 * substr_count($pattern, '{') + 2 * \strlen($pattern);
        }

        return $bytes;
    }
}
