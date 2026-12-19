<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Rfc;

use PhpParser\Node;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AbstractCollector;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassMetricsProviderInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\ClassWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareTrait;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionOwner;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionSourceInterface;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use SplFileInfo;

/** Publishes raw declaration facts; final RFC is computed after collection. */
final class RfcCollector extends AbstractCollector implements DeclarationIndexAwareInterface, ClassMetricsProviderInterface, TraitCompositionSourceInterface
{
    use DeclarationIndexAwareTrait;

    public const string FACTS = 'coupling.rfc-facts';

    public function __construct()
    {
        $this->visitor = new RfcVisitor();
    }

    public function owner(): TraitCompositionOwner
    {
        return TraitCompositionOwner::Rfc;
    }

    public function forComposition(): self
    {
        $projection = new self();
        $projection->visitor = RfcVisitor::forComposition();

        return $projection;
    }

    public function getName(): string
    {
        return 'rfc';
    }

    public function provides(): array
    {
        return [self::FACTS];
    }

    /** @param Node[] $ast */
    public function collect(SplFileInfo $file, array $ast): MetricBag
    {
        return new MetricBag();
    }

    /** @return list<ClassWithMetrics> */
    public function getClassesWithMetrics(RelativePath $file): array
    {
        \assert($this->visitor instanceof RfcVisitor);
        $classes = [];
        foreach ($this->visitor->getClassesData() as $facts) {
            $classes[] = $this->classWithMetrics(
                SymbolPath::forClass($facts->namespace, $facts->className),
                $file,
                $facts->startFilePos,
                $facts->line,
                static function (string $key) use ($facts): MetricBag {
                    $bag = new MetricBag();
                    foreach ($facts->wireRows($key) as $row) {
                        $bag = $bag->withEntry(self::FACTS, $row);
                    }

                    return $bag;
                },
            );
        }

        return $classes;
    }
}
