<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Cohesion;

use LogicException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Publishes file-local Cohesion fact rows under exact class declarations. */
trait CohesionFactProjectionTrait
{
    /**
     * @param array<int, LcomClassData|TccLccClassData> $classes
     * @param array<int, 'class'|'trait'>|null $compositionKinds
     *
     * @return list<ClassWithMetrics>
     */
    private function classesWithCohesionFacts(RelativePath $file, array $classes, string $factKey, ?array $compositionKinds = null): array
    {
        $result = [];
        foreach ($classes as $classData) {
            if ($compositionKinds !== null && !$classData instanceof LcomClassData) {
                throw new LogicException('Only LCOM collects trait composition declarations.');
            }
            $result[] = $this->classWithMetrics(
                SymbolPath::forClass($classData->namespace ?? '', $classData->className),
                $file,
                $classData->startFilePos,
                $classData->line,
                static function (string $key) use ($classData, $compositionKinds, $factKey): MetricBag {
                    $rows = $compositionKinds === null
                        ? CohesionFactWire::rows($classData)
                        : CohesionMemberWire::declarationRows($classData->declaration(), $key, $compositionKinds[$classData->startFilePos]);
                    $bag = new MetricBag();
                    foreach ($rows as $row) {
                        $bag = $bag->withEntry($factKey, $row);
                    }

                    return $bag;
                },
            );
        }

        return $result;
    }
}
