<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\AbstractCollector;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareTrait;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use SplFileInfo;

/**
 * Publishes what each file knows about its private members and its traits; the members left
 * unused are judged in {@see UnusedPrivateCompositionCollector}.
 */
final class UnusedPrivateCollector extends AbstractCollector implements DeclarationIndexAwareInterface, ClassMetricsProviderInterface
{
    use DeclarationIndexAwareTrait;

    public function __construct()
    {
        $this->visitor = new UnusedPrivateVisitor();
    }

    public function getName(): string
    {
        return 'unused-private';
    }

    /** @return list<string> */
    public function provides(): array
    {
        return [UnusedPrivateFacts::KEY];
    }

    public function collect(SplFileInfo $file, array $ast): MetricBag
    {
        return new MetricBag();
    }

    /** @return list<ClassWithMetrics> */
    public function getClassesWithMetrics(RelativePath $file): array
    {
        \assert($this->visitor instanceof UnusedPrivateVisitor);

        $result = [];
        foreach ($this->visitor->getClassData() as $data) {
            $bag = new MetricBag();
            foreach (UnusedPrivateFacts::rows($data) as $row) {
                $bag = $bag->withEntry(UnusedPrivateFacts::KEY, $row);
            }
            $result[] = $this->classWithMetrics(SymbolPath::forClass($data->namespace ?? '', $data->className), $file, $data->startFilePos, $data->line, $bag);
        }

        return $result;
    }
}
