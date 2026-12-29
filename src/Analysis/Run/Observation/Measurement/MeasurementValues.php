<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation\Measurement;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\PublicMetric;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolLevelProjection;

final class MeasurementValues
{
    /** @return iterable<array{int, int, int|float, 0|1|2|3}> */
    public static function rows(MetricRepositoryInterface $repository, MeasurementDefinitions $definitions): iterable
    {
        $id = 0;
        foreach (MeasurementSubjects::ordered($repository) as $info) {
            ++$id;
            $subject = $info->subject ?? MetricSubject::aggregate($info->symbolPath);
            $level = SymbolLevelProjection::ofDeclaration($info->symbolPath->getType());
            $bag = $repository->getSubject($subject);
            foreach (self::keys($bag, $definitions, $level, $subject) as $definition => $key) {
                yield [$id, $definition, $bag->require($key), self::quality($level, $key, $bag)];
            }
        }
    }

    /** @return array<int, string> Definition order within one bag, independent of collector order. */
    private static function keys(MetricBag $bag, MeasurementDefinitions $definitions, SymbolLevel $level, MetricSubject $subject): array
    {
        $keys = [];
        foreach ($bag->all() as $key => $value) {
            if (!PublicMetric::accepts($key)) {
                continue;
            }
            $definition = $definitions->id($level, $key, $subject);
            if ($definition !== null) {
                $keys[$definition] = $key;
            }
        }
        ksort($keys, \SORT_NUMERIC);

        return $keys;
    }

    /**
     * These two collectors supply local evidence even when their rules are
     * disabled. Arithmetic over a bound need not preserve its direction.
     *
     * @return 0|1|2|3
     */
    private static function quality(SymbolLevel $level, string $key, MetricBag $bag): int
    {
        if ($level === SymbolLevel::Class_ && $key === MetricName::DESIGN_DIT) {
            return match ($bag->get(MetricName::DESIGN_DIT_UNRESOLVED)) {
                0 => 1,
                1 => 2,
                default => 0,
            };
        }
        if ($level === SymbolLevel::Callable && $key === MetricName::COMPLEXITY_NPATH) {
            $cap = $bag->entries('npath-complexity.cap')[0]['value'] ?? null;

            return $cap === $bag->require($key) ? 3 : 1;
        }

        return 0;
    }
}
