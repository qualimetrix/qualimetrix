<?php

declare(strict_types=1);

namespace Qualimetrix\Reporting\FindingProjection;

use Closure;

use Qualimetrix\Analysis\Finding\Contract\Filter\ChannelFileScope;
use Qualimetrix\Analysis\Finding\Contract\Filter\FindingFilterStage;
use Qualimetrix\Analysis\Finding\Contract\Filter\NamespaceExclusionFilter;
use Qualimetrix\Analysis\Finding\Contract\Filter\PathExclusionFilter;
use Qualimetrix\Analysis\Finding\Contract\Filter\PredicateFilterStage;
use Qualimetrix\Core\Pattern\NamespaceMatcher;
use Qualimetrix\Core\Pattern\PathMatcher;
use Qualimetrix\Reporting\FindingProjection\Contract\FindingProjectionOptions;

/** Projects configured exclusions into their ordered finding filters. */
final class ConfiguredExclusionProjection
{
    private function __construct() {}

    /**
     * @param ?Closure(\Qualimetrix\Analysis\Finding\Contract\Finding, string): void $observeNamespace
     *
     * @return list<PredicateFilterStage>
     */
    public static function stages(FindingProjectionOptions $options, ChannelFileScope $fileScope, ?Closure $observeNamespace = null): array
    {
        $stages = [];
        if ($options->exclusions->suppressPaths !== []) {
            $stages[] = new PredicateFilterStage(
                FindingFilterStage::PathExclusion,
                new PathExclusionFilter(new PathMatcher($options->exclusions->suppressPaths), $fileScope),
            );
        }
        $matcher = new NamespaceMatcher($options->exclusions->suppressNamespaces);
        if (!$matcher->isEmpty()) {
            $stages[] = new PredicateFilterStage(
                FindingFilterStage::NamespaceExclusion,
                new NamespaceExclusionFilter($matcher, $fileScope, $observeNamespace),
            );
        }
        return $stages;
    }
}
