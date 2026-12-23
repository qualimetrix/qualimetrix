<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Configuration;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Policy\Architecture\Allow\LayerSelector;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;

/** @phpstan-import-type ReachBan from LayerPolicy */
final readonly class ReachValidator
{
    /** @param list<string> $path */
    public static function ceiling(ResolvedValueInterface $value, array $path): void
    {
        $spot = SectionSpot::node($path, $value);
        if ($spot->value() < 1) {
            throw $spot->refusal($spot->display() . ': must be a positive integer.');
        }
    }

    /**
     * Only exact references depend on declarations supplied by another writer.
     *
     * @param list<string>|null $layers null before merging
     *
     * @return list<ReachBan>
     */
    public static function bans(SectionSpot $list, ?array $layers = null): array
    {
        if (!$list->isWritten()) {
            return [];
        }
        $bans = [];
        $known = $layers === null ? null : array_flip($layers);
        foreach ($list->keys() as $index) {
            $entry = $list->child($index);
            if ($known === []) {
                throw $entry->refusal($list->display() . ' requires at least one layer.');
            }
            $name = self::required($entry->child('name'));
            if (!NamedView::validName($name) || isset($bans[$name])) {
                throw $entry->child('name')->refusal($entry->display() . ': expected a unique name matching [a-z][a-z0-9-]*.', written: $name);
            }
            $via = self::required($entry->child('via'));
            if ($via !== 'any' && $via !== 'unassigned') {
                throw $entry->child('via')->refusal($entry->display() . ': expected "any" or "unassigned".');
            }
            $from = self::selector($entry->child('from'), $known);
            $target = $entry->child('to');
            $to = self::selector($target, $known);
            AllowValidator::crossValidateCapturedTarget($target->display(), $from, $to, $target);
            $bans[$name] = compact('name', 'from', 'to', 'via');
        }

        return array_values($bans);
    }

    /** @param array<string,int>|null $known */
    private static function selector(SectionSpot $spot, ?array $known): LayerSelector
    {
        $raw = self::required($spot);
        $selector = CarriedValueForm::parseSelector($raw, $spot->display(), $spot);
        if ($known !== null && $selector->isExact() && !isset($known[$raw])) {
            throw $spot->refusal(\sprintf('%s: unknown layer "%s".', $spot->display(), $raw), written: $raw);
        }

        return $selector;
    }

    private static function required(SectionSpot $spot): string
    {
        $value = $spot->value();
        if (!\is_string($value) || $value === '') {
            throw $spot->refusal($spot->display() . ': a non-empty string is required.');
        }

        return $value;
    }
}
