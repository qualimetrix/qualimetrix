<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel;

use InvalidArgumentException;
use LogicException;
use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfigurationStoreInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyTraversalParticipantInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DerivedCollectorInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricCollectorInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionDocumentFormsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleDefinitionInterface;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionMode;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerComposition;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerSettings;
use RuntimeException;

/** Creates serializable tasks with compile-time metadata and current runtime configuration. */
final class FileProcessingTaskFactory
{
    private CollectionMode $mode = CollectionMode::Full;

    /**
     * @param class-string<DependencyTraversalParticipantInterface> $dependencyTraversalParticipantClass
     * @param list<class-string<MetricCollectorInterface>> $collectorClasses
     * @param list<class-string<DerivedCollectorInterface>> $derivedCollectorClasses
     * @param list<class-string<RuleDefinitionInterface>> $ruleClasses
     * @param list<class-string<MetricCollectorInterface>> $compositionSources
     */
    public function __construct(
        private readonly LcomCollectionConfigurationStoreInterface $lcomConfigurationStore,
        private readonly RuleOptionDocumentFormsInterface $documentForms,
        private readonly string $dependencyTraversalParticipantClass,
        private readonly array $collectorClasses = [],
        private readonly array $derivedCollectorClasses = [],
        private readonly array $ruleClasses = [],
        private readonly array $compositionSources = [],
    ) {
        if (!class_exists($dependencyTraversalParticipantClass)
            || !is_subclass_of($dependencyTraversalParticipantClass, DependencyTraversalParticipantInterface::class)
        ) {
            throw new InvalidArgumentException(\sprintf(
                'Dependency traversal participant class "%s" must implement %s.',
                $dependencyTraversalParticipantClass,
                DependencyTraversalParticipantInterface::class,
            ));
        }
    }

    public function forMode(CollectionMode $mode): self
    {
        if ($mode === $this->mode) {
            return $this;
        }
        if ($mode === CollectionMode::Declarations && $this->compositionSources === []) {
            throw new LogicException('Declaration workers require registered trait composition sources');
        }
        $factory = clone $this;
        $factory->mode = $mode;

        return $factory;
    }

    public function create(
        AbsolutePath $filePath,
        AbsolutePath $projectRoot,
        ?AbsolutePath $cacheDir,
        ?SourceVersionInterface $version = null,
    ): FileProcessingTask {
        return new FileProcessingTask(
            filePath: $filePath,
            settings: $this->settings($projectRoot, $cacheDir),
            // Read per task rather than once: the coordinator applies the
            // run's limit after the container that built this factory.
            memoryLimit: (string) \ini_get('memory_limit'),
            version: $version,
        );
    }

    private function settings(AbsolutePath $projectRoot, ?AbsolutePath $cacheDir): WorkerSettings
    {
        return new WorkerSettings(
            projectRoot: $projectRoot,
            composition: $this->composition(),
            documentForms: $this->documentForms,
            cacheDir: $cacheDir,
            lcomConfiguration: $this->lcomConfigurationStore->current(),
        );
    }

    public function composition(): WorkerComposition
    {
        $full = $this->mode === CollectionMode::Full;

        return new WorkerComposition(
            $full ? $this->collectorClasses : $this->compositionSources,
            $this->dependencyTraversalParticipantClass,
            $full ? $this->derivedCollectorClasses : [],
            $this->ruleClasses,
            $this->mode,
        );
    }

    public function assertWorkerComposition(): void
    {
        try {
            $this->composition()->assertInstantiable();
        } catch (RuntimeException $failure) {
            throw new LogicException($failure->getMessage(), 0, $failure);
        }
    }

    public function probe(AbsolutePath $projectRoot, ?AbsolutePath $cacheDir): WorkerProbeTask
    {
        return new WorkerProbeTask($this->settings($projectRoot, $cacheDir));
    }

    public function hasCollectors(): bool
    {
        return $this->composition()->collectorClasses !== [];
    }
}
