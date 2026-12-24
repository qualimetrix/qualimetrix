<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Reach;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ReachEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ReachPopulation;
use Qualimetrix\Core\Symbol\MetricSubject;

final class ForbiddenReachRule extends AbstractRule
{
    public const string NAME = ArchitectureChannels::FORBIDDEN_REACH;
    public const ChannelShape SHAPE = ChannelShape::Occurrence;
    public const string DOCS_PAGE = 'rules/architecture/reachability.md';
    public const int REMEDIATION_MINUTES = 30;
    public const string DESCRIPTION = 'Reports indirect static dependencies forbidden by a named reach policy.';
    private const string OCCURRENCE_KIND = 'architecture.forbidden-reach';

    public function __construct(RuleOptionsInterface $options, private readonly LayerEvidenceCollector $evidence)
    {
        parent::__construct($options);
    }

    /** @return class-string<ForbiddenReachOptions> */
    public static function getOptionsClass(): string
    {
        return ForbiddenReachOptions::class;
    }

    /** @return array<string,ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [self::NAME => ReachPopulation::declaration(self::NAME)];
    }

    public function analyze(AnalysisContext $context): array
    {
        $population = new ReachPopulation($context, self::NAME);
        if (!$this->options->isEnabled() || !$population->selected()) {
            return [];
        }
        $views = $this->evidence->reachViews($context);
        if (!array_any($views->all(), static fn($view): bool => $view->policy()->forbidReach !== [])) {
            return [];
        }
        $evidence = ReachEvidence::forViews($views);
        if (!$context->collectionComplete) {
            $evidence->reserveGap(self::NAME);
            $population->missing();
        }
        $graph = $context->dependencyGraph ?? throw new LogicException('Missing reach graph.');
        $result = $evidence->routes(static fn(ReachOutput $output): array => ForbiddenRoutes::evaluate($graph, $views, $output));
        foreach ($result['gaps'] as $gap) {
            $population->admit(PopulationIdentity::occurrence($gap['view'] . ':' . $gap['ban'], $gap['ordinal']), false);
        }
        $findings = [];
        foreach ($result['routes'] as $index => $route) {
            if ($population->admit(PopulationIdentity::occurrence('route', $index), true)) {
                $findings[] = self::finding($route['view'], $route['ban'], $route['path']);
            }
        }

        return $findings;
    }

    /** @param non-empty-list<Dependency> $path */
    private static function finding(string $view, string $ban, array $path): Finding
    {
        $exit = $path[0];
        $entry = $path[array_key_last($path)];
        $locations = [];
        $steps = [$exit->sourceLogical()->toString()];
        foreach ($path as $edge) {
            $file = $edge->location->file() ?? throw new LogicException('Missing reach site file.');
            $line = $edge->location->line() ?? throw new LogicException('Missing reach site line.');
            $locations[] = new Location($file, $line, precise: true);
            $steps[] = \sprintf('—[%s %s:%d]→ %s', $edge->type->value, $file->value(), $line, $edge->targetLogical()->toString());
        }

        return new Finding(
            location: array_pop($locations),
            subject: MetricSubject::declaration($entry->source),
            symbolPath: $entry->sourceLogical(),
            ruleName: self::NAME,
            code: self::NAME,
            message: \sprintf('View "%s": forbidden route "%s": %s. %s', $view, $ban, implode(' ', $steps), ReachPopulation::LIMITS),
            severity: Severity::Warning,
            relatedLocations: $locations,
            dependencyTarget: $entry->targetLogical(),
            dependencyType: $entry->type,
            occurrenceKey: OccurrenceKey::semantic(self::OCCURRENCE_KIND, [
                'view' => $view, 'ban' => $ban,
                'exitSource' => $exit->source->toCanonical(), 'exitTarget' => $exit->targetLogical()->toCanonical(), 'exitType' => $exit->type->value,
                'entrySource' => $entry->source->toCanonical(), 'entryTarget' => $entry->targetLogical()->toCanonical(), 'entryType' => $entry->type->value,
            ]),
        );
    }
}
