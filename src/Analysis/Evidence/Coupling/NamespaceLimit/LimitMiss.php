<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

final readonly class LimitMiss
{
    public string $option;
    public OccurrenceKey $occurrence;

    public bool $bound;

    /** @param list<string> $names */
    public function __construct(string $producer, private NamespaceLimit $limit, array $names)
    {
        $this->bound = array_any($names, $limit->pattern->matches(...));
        $this->option = 'rules.' . $producer . '.namespace.limits';
        $this->occurrence = OccurrenceKey::semantic('unmatched-namespace-limit', ['rule' => $producer, 'selector' => $limit->pattern->definition->display()]);
    }

    public function reachable(AnalysisContext $context): bool
    {
        $head = $this->limit->pattern->definition->value;
        $scope = $context->projectScope;
        return $context->collectionComplete && $context->namespaceTree !== null
            && ($scope->namespaceHeads['declared'] ?? false)
            && ($scope->namespaceHeads['available'][$head] ?? false)
            && $scope->judgesBesideRemovedCode();
    }

    public function judged(AnalysisContext $context, NamespaceRoster $roster): bool
    {
        $definition = $this->limit->pattern->definition;
        $scope = $context->projectScope;
        // An added source can change which spelling wins the case-folded namespace.
        if ($scope->projectSourcesChanged() && $roster->canonicalMatch($this->limit) !== null) {
            return false;
        }
        return $this->limit->pattern->isExact()
            ? $scope->judgesExactNamespace($definition->value)
            : $scope->judgesNamespaceSubtree($definition->value);
    }

    public function gap(AnalysisContext $context, NamespaceRoster $roster): string
    {
        $scope = $context->projectScope;
        $head = $this->limit->pattern->definition->value;
        if (!$context->collectionComplete || !$roster->complete || $context->namespaceTree === null) {
            return 'The declaration inventory is incomplete. Check parse and file access errors.';
        }
        if ($scope->projectSourcesChanged()) {
            return 'Rerun without CLI overrides for paths, exclusions, generated files, autoload-dev or presets.';
        }
        if (!($scope->namespaceHeads['available'][$head] ?? false) || !($scope->namespaceHeads['declared'] ?? false)) {
            return 'Check the PSR-4 mappings for this selector and access to their directories, including autoload-dev.';
        }
        if ($scope->withheldBy() !== []) {
            return implode(' ', array_map(static fn($door): string => $door->measurementGap(), $scope->withheldBy()));
        }
        return 'Check paths, exclude and include_generated for omitted sources that could match this selector.';
    }

    public function identity(): PopulationIdentity
    {
        return PopulationIdentity::namespaceLimit($this->limit->pattern->definition->display(), $this->option, $this->occurrence->value);
    }

    public function finding(string $code, NamespaceRoster $roster): Finding
    {
        $path = SymbolPath::forProject();
        $canonical = $roster->canonicalMatch($this->limit);
        $reason = $canonical === null
            ? 'matched no namespace declaring a type of its own.'
            : \sprintf('does not match the canonical spelling "%s". Namespace selectors are case-sensitive.', $canonical);
        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate($path),
            symbolPath: $path,
            ruleName: $code,
            code: $code,
            message: \sprintf('The selector "%s" in %s %s %s', $this->limit->pattern->definition->display(), $this->option, $reason, $this->limit->writers->sentence()),
            severity: Severity::Error,
            metricValue: 1,
            occurrenceKey: $this->occurrence,
        );
    }
}
