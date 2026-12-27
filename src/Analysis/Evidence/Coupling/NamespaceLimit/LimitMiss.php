<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Pattern\SelectorKind;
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

    public function judged(AnalysisContext $context): bool
    {
        $definition = $this->limit->pattern->definition;
        $scope = $context->projectScope;
        return $definition->kind === SelectorKind::Exact
            ? $scope->judgesExactNamespace($definition->value)
            : $scope->judgesNamespaceSubtree($definition->value);
    }

    public function installed(AnalysisContext $context): bool
    {
        return $this->limit->writers->writtenOnlyBy($context->projectScope->installedConfigurationSources());
    }

    /** @param list<string> $installed */
    public function identity(array $installed): PopulationIdentity
    {
        return PopulationIdentity::namespaceLimit($this->limit->pattern->definition->display(), $this->option, $this->occurrence->value, $installed);
    }

    /** @return list<string> */
    public function sources(): array
    {
        $sources = [];
        foreach ($this->limit->writers->origins as $origin) {
            $sources[] = $origin->describe();
        }
        return $sources;
    }

    public function finding(string $code): Finding
    {
        $path = SymbolPath::forProject();
        return new Finding(
            location: Location::none(),
            subject: MetricSubject::aggregate($path),
            symbolPath: $path,
            ruleName: $code,
            code: $code,
            message: \sprintf('The selector "%s" in %s matched no namespace declaring a type of its own. %s', $this->limit->pattern->definition->display(), $this->option, $this->limit->writers->sentence()),
            severity: Severity::Warning,
            metricValue: 1,
            occurrenceKey: $this->occurrence,
        );
    }
}
