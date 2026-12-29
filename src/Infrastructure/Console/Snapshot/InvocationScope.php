<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use LogicException;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MeasuredRunResult;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureScope;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Infrastructure\Console\RunSetup\Observation\ObservedConfiguration;

final class InvocationScope
{
    public function __construct(private ?ObservedConfiguration $configuration, private readonly InstallLimits $limits) {}

    public function close(): void
    {
        $this->configuration = null;
    }

    public function requested(RunConfiguration $run): ?CaptureScope
    {
        $identity = $this->configuration?->identity($run);

        return $identity === null ? null : $this->measured($run, null, $identity);
    }

    /** @param array{string, array{paths: list<string>, namespaces: list<string>}} $identity */
    public function measured(RunConfiguration $run, ?MeasuredRunResult $measured, array $identity): ?CaptureScope
    {
        $budget = new ScopeBudget($this->limits->maxEntries, $this->limits->maxBytes);
        if (!$budget->row($identity[0])) {
            return null;
        }
        $exclusions = [];
        foreach ($run->pathExcludes as $selector) {
            $definition = $selector->definition;
            if (!$budget->row($definition->kind->value, ':', $definition->value)) {
                return null;
            }
            $exclusions[] = $definition->display();
        }

        return new CaptureScope(
            $measured === null ? $run->projectScope : ($measured->projectScope ?? throw new LogicException('Observed analysis requires measured scope.')),
            $identity[0],
            $exclusions,
            $identity[1],
            $run->generatedFilePolicy->name,
            $run->autoloadDevPolicy->name,
            $run->hasLiteralNamespaceSuppression,
        );
    }
}
