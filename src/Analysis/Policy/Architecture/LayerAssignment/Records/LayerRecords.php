<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerLifecycle;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use UnexpectedValueException;

final class LayerRecords
{
    /**
     * @param array<string,mixed> $entry
     *
     * @return iterable<list<mixed>>
     */
    public static function encode(array $entry): iterable
    {
        yield [
            'entry', $entry['name'], $entry['template'], $entry['lifecycle'], $entry['exclude'] !== null,
            $entry['exposes'] === null ? null : \count($entry['exposes']),
        ];
        yield from MembershipRecords::encode($entry);
        foreach ($entry['exposes'] ?? [] as $value) {
            yield ['value', $value];
        }
    }

    /** @return array{string,LayerDefinition|TemplateLayerDefinition} */
    public static function decode(AssignmentInput $input): array
    {
        [, $name, $inputTemplate, $lifecycle, $negative, $exposures] = $input->read('entry', 5);
        $name = $input->text($name);
        AssignmentInput::same(TemplateLayerDefinition::containsCaptureVariable($name), $inputTemplate);
        $membership = MembershipRecords::decode($input, $negative, $name);
        $exposes = self::exposure($input, $exposures);
        if ($inputTemplate === true) {
            AssignmentInput::same($lifecycle, null);
            $input->compilation($name);
            self::templateCriteria($membership);

            return [$name, new TemplateLayerDefinition($name, $membership, $exposes)];
        }
        $states = array_column(LayerLifecycle::cases(), null, 'name');
        $state = $states[$input->text($lifecycle)] ?? throw new UnexpectedValueException('Invalid layer lifecycle.');

        return [$name, new LayerDefinition($name, $membership, $state, exposedPatterns: $exposes)];
    }

    /** @return list<string>|null */
    private static function exposure(AssignmentInput $input, mixed $count): ?array
    {
        if ($count === null) {
            return null;
        }
        $patterns = $input->strings($count);
        foreach ($patterns as $pattern) {
            $input->compilation($pattern);
        }

        return $patterns;
    }

    private static function templateCriteria(MembershipSpec $spec): void
    {
        if ($spec->mode === MatchMode::Any) {
            AssignmentInput::same(array_all($spec->patterns, CapturePattern::isCaptureProducing(...)), true);
            foreach ([$spec->suffix, $spec->attributes, $spec->memberAttributes, $spec->implements, $spec->extends] as $values) {
                AssignmentInput::same($values, []);
            }
        }
    }
}
