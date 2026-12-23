<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

/** Ordered positive and optional negative criteria shared by layers and entry points. */
final class MembershipRecords
{
    private const array KINDS = ['patterns', 'suffix', 'attributes', 'implements', 'extends', 'memberAttributes'];

    /**
     * @param array<string,mixed> $entry
     *
     * @return iterable<list<mixed>>
     */
    public static function encode(array $entry): iterable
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

    public static function decode(AssignmentInput $input, mixed $negative, ?string $layer = null): MembershipSpec
    {
        $excluded = $input->flag($negative);
        $positive = self::criteria($input, $layer);
        $exclude = $excluded ? new ExcludeSpec(...self::criteria($input, $layer)) : null;

        return new MembershipSpec(...$positive, exclude: $exclude);
    }

    /** @return array{patterns:list<string>,suffix:list<string>,attributes:list<string>,implements:list<string>,extends:list<string>,memberAttributes:list<string>,mode:MatchMode} */
    private static function criteria(AssignmentInput $input, ?string $layer): array
    {
        $row = $input->read('criteria', 7);
        $mode = MatchMode::from($input->text($row[1]));
        [$patterns, $suffix, $attributes, $implements, $extends, $memberAttributes] = $input->lists(\array_slice($row, 2));
        if ($layer === null) {
            foreach ([$suffix, $attributes, $implements, $extends, $memberAttributes] as $values) {
                AssignmentInput::same(array_any($values, TemplateLayerDefinition::containsCaptureVariable(...)), false);
            }
        }
        self::patterns($input, $layer, $patterns);
        AssignmentInput::same(array_any($suffix, static fn(string $item): bool => str_contains($item, '\\')), false);
        foreach ([$attributes, $implements, $extends, $memberAttributes] as $names) {
            foreach ($names as $type) {
                AssignmentInput::same($type, PhpBuiltinClassRegistry::spelling(ltrim($type, '\\')));
            }
        }

        return compact('patterns', 'suffix', 'attributes', 'implements', 'extends', 'memberAttributes', 'mode');
    }

    /** @param list<string> $patterns */
    private static function patterns(AssignmentInput $input, ?string $layer, array $patterns): void
    {
        $template = $layer !== null && TemplateLayerDefinition::containsCaptureVariable($layer);
        foreach ($patterns as $pattern) {
            $input->compilation($pattern, $template ? 3 : 1);
            AssignmentInput::same(str_starts_with($pattern, 'subtree:') && $pattern !== 'subtree:', false);
            if (!$template) {
                AssignmentInput::same(CapturePattern::isCaptureProducing($pattern), false);
            }
            if ($layer === null) {
                CapturePattern::compile($pattern);
            }
        }
    }
}
