<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Rfc;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\AggregationStrategy;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\GlobalContextCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinition;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricReach;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionCheckInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\TraitComposition\TraitCompositionOwner;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;

/**
 * Publishes RFC = |M| + |Ri outside M| on exact declarations.
 * M counts exposed own and imported methods, including abstract methods and
 * property hooks. It also counts an enum's implicit cases() method and a backed
 * enum's implicit from() and tryFrom() methods. Responses resolve declared targets
 * when the run knows them; unknown receivers and unread ancestors retain the
 * method-name fallback. Global functions are a PHP adaptation and use a
 * separate response identity.
 */
final class RfcGlobalCollector implements GlobalContextCollectorInterface, TraitCompositionCheckInterface
{
    public function owner(): TraitCompositionOwner
    {
        return TraitCompositionOwner::Rfc;
    }

    /** @return Closure(): void */
    public function prepareCompositionCheck(DependencyGraphInterface $graph, MetricRepositoryInterface $repository): Closure
    {
        $index = RfcDeclarationIndex::forComposition($graph, $repository);

        $members = new RfcEffectiveMembers($index);

        return $this->compositionCheck($index, $graph, static function (RfcDeclarationFacts $consumer) use ($members): void {
            $members->compose($consumer);
        });
    }

    /**
     * A call can resolve a later consumer first. Refusing its file can
     * remove a trait needed to diagnose an earlier consumer on retry.
     *
     * @param Closure(RfcDeclarationFacts): void $compose
     *
     * @return Closure(): void
     */
    private function compositionCheck(RfcDeclarationIndex $index, DependencyGraphInterface $graph, Closure $compose): Closure
    {
        return static function () use ($index, $graph, $compose): void {
            foreach ($index->consumers($graph) as $consumer) {
                $compose($consumer);
            }
        };
    }

    public function getName(): string
    {
        return $this->owner()->value . '-global';
    }

    public function requires(): array
    {
        return [RfcCollector::FACTS];
    }

    public function getMetricReach(): MetricReach
    {
        return MetricReach::Run;
    }

    /** @return array{string, string, string} Total, own and external responses. */
    public function provides(): array
    {
        return [MetricName::COUPLING_RFC, MetricName::COUPLING_RFC_OWN, MetricName::COUPLING_RFC_EXTERNAL];
    }

    public function getMetricDefinitions(): array
    {
        $definitions = [];
        foreach ($this->provides() as $name) {
            $definitions[] = new MetricDefinition(name: $name, collectedAt: SymbolLevel::Class_, aggregations: [
                SymbolLevel::Namespace_->value => [AggregationStrategy::Sum, AggregationStrategy::Average, AggregationStrategy::Max, AggregationStrategy::Percentile95],
                SymbolLevel::Project->value => [AggregationStrategy::Sum, AggregationStrategy::Average, AggregationStrategy::Max, AggregationStrategy::Percentile95],
            ]);
        }

        return $definitions;
    }

    public function calculate(DependencyGraphInterface $graph, MetricRepositoryInterface $repository): void
    {
        $index = RfcDeclarationIndex::forResponses($graph, $repository);
        $resolver = new RfcResponseResolver($index);
        [$total, $own, $external] = $this->provides();
        $this->compositionCheck($index, $graph, $resolver->prepareComposition(...))();
        foreach ($index->declarations() as $declaration) {
            $counts = $resolver->counts($declaration);
            $subject = MetricSubject::declaration($declaration->declaration);
            $repository->addSubjectScalar($subject, $total, $counts['own'] + $counts['external']);
            $repository->addSubjectScalar($subject, $own, $counts['own']);
            $repository->addSubjectScalar($subject, $external, $counts['external']);
        }
    }
}
