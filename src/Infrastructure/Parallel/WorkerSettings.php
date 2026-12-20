<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Parallel;

use Qualimetrix\Analysis\Evidence\Cohesion\Contract\LcomCollectionConfiguration;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionDocumentFormsInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerComposition;

/** Processor cache inputs shared by the startup probe and file tasks. */
final readonly class WorkerSettings
{
    public function __construct(
        public AbsolutePath $projectRoot,
        public WorkerComposition $composition,
        public RuleOptionDocumentFormsInterface $documentForms,
        public ?AbsolutePath $cacheDir = null,
        public LcomCollectionConfiguration $lcomConfiguration = new LcomCollectionConfiguration(),
    ) {}

    public function cacheKey(): string
    {
        // Include collector and rule classes in cache key to detect changes.
        // Sort each list so a permutation of the same set produces an identical
        // hash — DI tag iteration is deterministic within a process, but the
        // cache should not depend on registration order across processes.
        $sortedCollectors = $this->composition->collectorClasses;
        sort($sortedCollectors);
        $sortedDerived = $this->composition->derivedCollectorClasses;
        sort($sortedDerived);
        $sortedRules = $this->composition->ruleClasses;
        sort($sortedRules);

        $collectorsHash = md5(implode('|', $sortedCollectors) . '||' . implode('|', $sortedDerived));
        $rulesHash = md5(implode('|', $sortedRules));
        $configHash = md5(serialize($this->lcomConfiguration));

        return $this->projectRoot->value()
            . '|' . $this->composition->mode->value
            . '|' . ($this->cacheDir?->value() ?? 'no-cache')
            . '|' . $collectorsHash
            . '|' . $rulesHash
            . '|' . $configHash
            . '|' . md5(serialize($this->documentForms))
            . '|' . $this->composition->dependencyTraversalParticipantClass;
    }
}
