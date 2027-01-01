<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Policy\Architecture\Contract\RequiredRootEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use WeakMap;

/**
 * One final survey per prepared graph. Each view partitions the same gaps differently.
 * Neither cache value retains its key. Placement uncertainty is independent of file coverage.
 *
 * @phpstan-type Statuses array<string, 'active'|'stale'|'unknown'>
 */
final class RootExceptionStatus
{
    /** @var WeakMap<RequiredRoots, Statuses|false> */
    private readonly WeakMap $views;
    private readonly RootGaps $gaps;
    private bool $stopped = false;

    private function __construct(RequiredRootEvidence $evidence, private readonly RootWork $budget)
    {
        $this->views = new WeakMap();
        $this->gaps = new RootGaps($evidence->gaps);
    }

    /** @return Statuses|false Missing entries are unknown; false withholds the channel on exhaustion. */
    public static function forView(AnalysisContext $context, ?RequiredRootEvidence $evidence, RequiredRoots $policy, ?RootWork $budget = null): array|false
    {
        if ($policy->exceptions === [] || !$context->collectionComplete || $context->projectScope->projectSourcesChanged()
            || !isset($evidence->directories['.']) || $evidence->incomplete !== null) {
            return [];
        }

        /** @var WeakMap<RequiredRootEvidence, self> $surveys */
        static $surveys = new WeakMap();
        $survey = $surveys[$evidence] ??= new self($evidence, $budget ?? new RootWork());

        return $survey->statuses($evidence, $policy);
    }

    /** @return Statuses|false */
    private function statuses(RequiredRootEvidence $evidence, RequiredRoots $policy): array|false
    {
        if ($this->stopped) {
            return $this->views[$policy] ?? false;
        }
        return $this->views[$policy] ??= $this->evaluate($evidence, $policy);
    }

    /** @param array<string, RootAnswer> $answers */
    public static function attach(AnalysisContext $context, ?RequiredRootEvidence $evidence, RequiredRoots $policy, array $answers): void
    {
        $statuses = self::forView($context, $evidence, $policy);
        foreach ($policy->exceptions as $file => $reason) {
            $answer = $answers[$policy->deepestRoot($file)] ?? null;
            if ($answer === null) {
                continue;
            }
            if ($statuses === false && $answer->exceptions === []) {
                $answer->reasons[] = 'Required root exception observation limit reached.';
            }
            $answer->exception($file, $reason, $statuses[$file] ?? 'unknown');
        }
    }

    /** @return Statuses|false */
    private function evaluate(RequiredRootEvidence $evidence, RequiredRoots $policy): array|false
    {
        try {
            $unknown = $this->incompleteRoots($evidence, $policy);
            $statuses = [];
            foreach ($policy->exceptions as $file => $_) {
                $this->budget->assignment->record([$file]);
                $root = $policy->deepestRoot($file);
                if ($root === null || isset($unknown[$root])) {
                    $statuses[$file] = 'unknown';
                } else {
                    $statuses[$file] = \in_array($evidence->files[$file] ?? null, ['generated', 'omitted'], true) ? 'active' : 'stale';
                }
            }
            return $statuses;
        } catch (AssignmentLimit) {
            $this->stopped = true;
            return false;
        }
    }

    /** @return array<string, true> */
    private function incompleteRoots(RequiredRootEvidence $evidence, RequiredRoots $policy): array
    {
        $unknown = [];
        foreach ($policy->roots as $root => $_) {
            $this->budget->assignment->record([$root]);
            if ($this->gaps->gap($root) !== null) {
                $unknown[$root] = true;
            }
        }
        foreach ($evidence->gaps as $path => $_) {
            $this->budget->assignment->record([(string) $path]);
            // An exact child directory belongs to itself, never to its parent.
            if (!isset($policy->roots[$path])) {
                $root = $policy->deepestRoot((string) $path);
                if ($root !== null) {
                    $unknown[$root] = true;
                }
            }
        }
        return $unknown;
    }
}
