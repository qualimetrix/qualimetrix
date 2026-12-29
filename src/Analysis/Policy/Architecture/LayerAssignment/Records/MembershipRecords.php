<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records;

use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ExcludeSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

/** Ordered positive and optional negative criteria shared by layers and entry points. */
final class MembershipRecords
{
    /** @return list<MembershipSpec> */
    public static function entryPoints(AssignmentInput $input, int $points): array
    {
        $clauses = [];
        for ($i = 0; $i < $points; ++$i) {
            [, $index, $exclude] = $input->read('entryPoint', 2);
            AssignmentInput::same($index, $i);
            $clause = self::decode($input, $exclude);
            $input->work->appending(\count($clauses));
            $clauses[] = $clause;
        }

        return $clauses;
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

    public static function instance(AssignmentInput $input, MembershipSpec $spec): MembershipSpec
    {
        $positive = self::concreteCriteria($input, $spec);
        $exclude = $spec->exclude === null ? null : new ExcludeSpec(...self::concreteCriteria($input, $spec->exclude));

        return new MembershipSpec(...$positive, exclude: $exclude);
    }

    /** @return array{patterns:list<string>,suffix:list<string>,attributes:list<string>,implements:list<string>,extends:list<string>,memberAttributes:list<string>,mode:MatchMode} */
    private static function concreteCriteria(AssignmentInput $input, MembershipSpec|ExcludeSpec $spec): array
    {
        $patterns = $input->strings(\count($spec->patterns));
        foreach ($patterns as $pattern) {
            $input->compilation($pattern);
            AssignmentInput::same(CapturePattern::compile($pattern)->variableNames, []);
        }

        return [
            'patterns' => $patterns,
            'suffix' => $spec->suffix,
            'attributes' => $spec->attributes,
            'memberAttributes' => $spec->memberAttributes,
            'implements' => $spec->implements,
            'extends' => $spec->extends,
            'mode' => $spec->mode,
        ];
    }

    public static function templateCriteria(MembershipSpec $spec): void
    {
        if ($spec->mode === MatchMode::Any) {
            AssignmentInput::same(array_all($spec->patterns, CapturePattern::isCaptureProducing(...)), true);
            foreach ([$spec->suffix, $spec->attributes, $spec->memberAttributes, $spec->implements, $spec->extends] as $values) {
                AssignmentInput::same($values, []);
            }
        }
    }

    /** @return list<array{kind:string,value:string}> */
    public static function matched(AssignmentInput $input, MembershipSpec $spec): array
    {
        $criteria = [];
        $input->work->checkMemory(3072);
        foreach (MatchedCriterionKind::cases() as $criterion) {
            $values = self::values($spec, $criterion);
            if ($values === []) {
                continue;
            }
            if (!$input->atCriterion($criterion->value)) {
                AssignmentInput::same($spec->mode, MatchMode::Any);

                continue;
            }
            [, , $value] = $input->read('criterion', 2);
            AssignmentInput::same(\in_array($value, $values, true), true);
            $criteria[] = ['kind' => $criterion->value, 'value' => $input->text($value)];
        }
        AssignmentInput::same($criteria !== [], true);

        return $criteria;
    }

    /** @return list<string> */
    private static function values(MembershipSpec $spec, MatchedCriterionKind $criterion): array
    {
        return match ($criterion) {
            MatchedCriterionKind::Pattern => $spec->patterns,
            MatchedCriterionKind::Suffix => $spec->suffix,
            MatchedCriterionKind::Attribute => $spec->attributes,
            MatchedCriterionKind::MemberAttribute => $spec->memberAttributes,
            MatchedCriterionKind::Implements => $spec->implements,
            MatchedCriterionKind::Extends => $spec->extends,
        };
    }
}
