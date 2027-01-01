<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\EntryPoint;

use LogicException;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachWork;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\EntryReach;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ReachEvidence;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ReachPopulation;
use Qualimetrix\Core\Symbol\MetricSubject;

/** @phpstan-import-type Complement from ReachEvidence */
final class UnreachedDeclarationRule extends AbstractRule
{
    public const string NAME = ArchitectureChannels::UNREACHED_DECLARATION;
    public const ChannelShape SHAPE = ChannelShape::Occurrence;
    public const string DOCS_PAGE = 'rules/architecture/reachability.md';
    public const int REMEDIATION_MINUTES = 5;
    public const string DESCRIPTION = 'Lists declarations statically unreached from configured entry points in the analysed scope.';

    public function __construct(RuleOptionsInterface $options, private readonly LayerEvidenceCollector $evidence)
    {
        parent::__construct($options);
    }

    /** @return class-string<UnreachedDeclarationOptions> */
    public static function getOptionsClass(): string
    {
        return UnreachedDeclarationOptions::class;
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
        $evidence = ReachEvidence::forViews($views);
        if (!$context->collectionComplete) {
            $evidence->reserveGap(self::NAME);
            $population->missing();
            return [];
        }
        $result = $evidence->complement(static function (ReachOutput $output) use ($context, $views): array {
            $graph = $context->dependencyGraph ?? throw new LogicException('Missing entry graph.');
            $classes = $views->classes ?? throw new LogicException('Missing prepared class set.');
            $work = new ReachWork($views->maxReachWork);
            $outcomes = EntryCriteria::live($classes, $views->entryPoints, $work);
            $result = EntryReach::classify($graph, $outcomes, $context->collectionComplete, $work);
            self::reserve($graph->getClassLikeDeclarations(), $result, $output);
            return $result;
        });
        if ($result['roots'] === []) {
            $evidence->reserveGap(self::NAME);
            $population->missing();
            return [];
        }

        return self::findings($context, $population, $result);
    }

    /**
     * @param list<ClassLikeDeclaration> $declarations
     * @param Complement $result
     */
    private static function reserve(array $declarations, array $result, ReachOutput $output): void
    {
        $reserve = array_fill_keys($result['unreached'], true) + array_fill_keys($result['uncertain'], true);
        foreach ($declarations as $declaration) {
            $name = $declaration->logical->symbolPath->toString();
            if (isset($reserve[$name])) {
                $output->reserveResult([$name, $declaration->declaration->toCanonical()]);
            }
        }
    }

    /**
     * @param Complement $result
     *
     * @return list<Finding>
     */
    private static function findings(AnalysisContext $context, ReachPopulation $population, array $result): array
    {
        $graph = $context->dependencyGraph ?? throw new LogicException('Missing entry graph.');
        $unreached = array_fill_keys($result['unreached'], true);
        $certain = array_fill_keys($result['uncertain'], false);
        $lines = [];
        foreach ($context->metrics->allClassDeclarations() as $info) {
            if ($info->subject !== null) {
                $lines[$info->subject->toCanonical()] = $info->line;
            }
        }
        $findings = [];
        foreach ($graph->getClassLikeDeclarations() as $declaration) {
            $path = $declaration->declaration;
            $name = $declaration->logical->symbolPath->toString();
            if (!$population->admit(PopulationIdentity::declaration($path), $certain[$name] ?? true) || !isset($unreached[$name])) {
                continue;
            }
            $subject = MetricSubject::declaration($path);
            $line = $lines[$subject->toCanonical()] ?? throw new LogicException('Missing declaration line.');
            $findings[] = new Finding(
                location: new Location($path->file, $line, precise: true),
                subject: $subject,
                symbolPath: $path->logical,
                ruleName: self::NAME,
                code: self::NAME,
                message: $name . ' is statically unreached from configured entry points in this scope. ' . ReachPopulation::LIMITS,
                severity: Severity::Info,
            );
        }

        return $findings;
    }
}
