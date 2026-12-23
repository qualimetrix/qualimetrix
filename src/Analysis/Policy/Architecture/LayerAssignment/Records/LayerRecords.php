<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerLifecycle;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;
use UnexpectedValueException;

final class LayerRecords
{
    private const array KINDS = ['patterns', 'suffix', 'attributes', 'implements', 'extends', 'memberAttributes'];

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
        yield from self::sides($entry);
        foreach ($entry['exposes'] ?? [] as $value) {
            yield ['value', $value];
        }
    }

    /**
     * @param array<string,mixed> $entry
     *
     * @return iterable<list<mixed>>
     */
    public static function sides(array $entry): iterable
    {
        foreach ([$entry['membership'], $entry['exclude']] as $side) {
            if ($side === null) {
                continue;
            }
            yield ['criteria', $side['mode'], ...array_map(static fn(string $kind): int => \count($side[$kind]), self::KINDS)];
            foreach (self::KINDS as $kind) {
                foreach ($side[$kind] as $value) {
                    yield ['value', $value];
                }
            }
        }
    }

    /** @return array{string,LayerDefinition|TemplateLayerDefinition} */
    public static function decode(AssignmentInput $input): array
    {
        [, $name, $inputTemplate, $lifecycle, $negative, $exposures] = $input->read('entry', 5);
        $name = $input->text($name);
        AssignmentInput::same(TemplateLayerDefinition::containsCaptureVariable($name), $inputTemplate);
        $membership = self::membership($input, $input->flag($negative), $name);
        $exposes = self::exposure($input, $exposures);
        if ($inputTemplate === true) {
            AssignmentInput::same($lifecycle, null);
            (new MembershipWork($input->work))->compilation(\strlen($name), 1);
            self::templateCriteria($membership);

            return [$name, new TemplateLayerDefinition($name, $membership, $exposes)];
        }
        $states = array_column(LayerLifecycle::cases(), null, 'name');
        $state = $states[$input->text($lifecycle)] ?? throw new UnexpectedValueException('Invalid layer lifecycle.');

        return [$name, new LayerDefinition($name, $membership, $state, exposedPatterns: $exposes)];
    }

    public static function membership(AssignmentInput $input, bool $negative, ?string $name = null): MembershipSpec
    {
        $positive = self::criteria($input, $name);
        $exclude = $negative ? new ExcludeSpec(...self::criteria($input, $name)) : null;

        return new MembershipSpec(...$positive, exclude: $exclude);
    }

    /** @return array{patterns:list<string>,suffix:list<string>,attributes:list<string>,implements:list<string>,extends:list<string>,memberAttributes:list<string>,mode:MatchMode} */
    private static function criteria(AssignmentInput $input, ?string $name): array
    {
        $row = $input->read('criteria', 7);
        $mode = MatchMode::from($input->text($row[1]));
        [$patterns, $suffix, $attributes, $implements, $extends, $memberAttributes] = $input->lists(\array_slice($row, 2));
        if ($name === null) {
            foreach ([$suffix, $attributes, $implements, $extends, $memberAttributes] as $values) {
                AssignmentInput::same(array_any($values, TemplateLayerDefinition::containsCaptureVariable(...)), false);
            }
        }
        self::patterns($input, $name, $patterns);
        AssignmentInput::same(array_any($suffix, static fn(string $item): bool => str_contains($item, '\\')), false);
        foreach ([$attributes, $implements, $extends, $memberAttributes] as $names) {
            foreach ($names as $type) {
                AssignmentInput::same($type, PhpBuiltinClassRegistry::spelling(ltrim($type, '\\')));
            }
        }

        return compact('patterns', 'suffix', 'attributes', 'implements', 'extends', 'memberAttributes', 'mode');
    }

    /** @param list<string> $patterns */
    private static function patterns(AssignmentInput $input, ?string $name, array $patterns): void
    {
        $budget = new MembershipWork($input->work);
        $template = $name !== null && TemplateLayerDefinition::containsCaptureVariable($name);
        foreach ($patterns as $pattern) {
            $budget->compilation(\strlen($pattern), $template ? 3 : 1);
            AssignmentInput::same(str_starts_with($pattern, 'subtree:') && $pattern !== 'subtree:', false);
            if (!$template) {
                AssignmentInput::same(CapturePattern::isCaptureProducing($pattern), false);
            }
            if ($name === null) {
                CapturePattern::compile($pattern);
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
        $budget = new MembershipWork($input->work);
        foreach ($patterns as $pattern) {
            $budget->compilation(\strlen($pattern), 1);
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
