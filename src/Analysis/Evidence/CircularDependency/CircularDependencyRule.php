<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CircularDependency;

use Qualimetrix\Analysis\Evidence\CircularDependency\Contract\CircularDependencyPreparationInterface;
use Qualimetrix\Analysis\Evidence\CircularDependency\Edge\SiteExplanation;
use Qualimetrix\Analysis\Evidence\CircularDependency\Edge\SiteFinding;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\Attribute\CliAlias;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Core\Observation\WorseDirection;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Detects circular dependencies between classes.
 *
 * Circular dependencies (A depends on B, B depends on C, C depends on A) are
 * architectural anti-patterns that make code harder to test, understand, and maintain.
 *
 * This rule reads the prepared cycle result owned by this capability.
 */
#[CliAlias('circular-deps', 'enabled')]
#[CliAlias('max-cycle-size', 'maxCycleSize')]
final class CircularDependencyRule extends AbstractRule
{
    public const string NAME = CircularDependencyPreparationInterface::PRODUCER_RULE_NAME;

    public const string DESCRIPTION = 'Detects circular dependencies between classes. For declared layer boundaries, see architecture.layer-violation.';
    public const string DOCS_PAGE = 'rules/architecture/cycles.md';

    public const int REMEDIATION_MINUTES = 120;

    public const ChannelShape SHAPE = ChannelShape::Magnitude;
    public function __construct(
        RuleOptionsInterface $options,
        private readonly CircularDependencyAnalysis $analysis,
    ) {
        parent::__construct($options);
    }

    /**
     * @return list<Finding>
     */
    public function analyze(AnalysisContext $context): array
    {
        if (!$this->options->isEnabled()) {
            return [];
        }

        \assert($this->options instanceof CircularDependencyOptions);

        $declarations = self::channelDeclarations();
        $findings = [];
        $projectSubject = MetricSubject::aggregate(SymbolPath::forProject());

        foreach ($this->analysis->all() as $cycle) {
            $classes = $cycle->getClasses();
            \assert($classes !== [], 'CircularDependencyRule invariant: cycle has at least one class');
            $memberCanonicals = array_map(static fn(SymbolPath $class): string => $class->toCanonical(), $classes);
            sort($memberCanonicals);

            $identity = PopulationIdentity::cycle($memberCanonicals);
            $inputs = [GateInput::ruleNumber('max-cycle-size', $cycle->getSize(), $this->options->maxCycleSize)];
            $eligible = $context->admit(
                self::NAME,
                new FindingChannel(self::NAME),
                SymbolLevel::Project,
                $identity,
                $declarations[self::NAME],
                $inputs,
            );
            $sites = $this->options->reportEdges && $context->admit(
                self::NAME,
                new FindingChannel(SiteFinding::CHANNEL),
                SymbolLevel::Class_,
                $identity,
                $declarations[SiteFinding::CHANNEL],
                $inputs,
            );
            if (!$eligible) {
                continue;
            }
            $severity = $this->getEffectiveSeverity($context, $this->options, $projectSubject, $cycle->getSize());
            if ($severity === null) {
                continue;
            }

            $findings[] = CycleFinding::of($cycle, $projectSubject, $severity, $memberCanonicals);
            if ($sites) {
                $heading = \sprintf('Class cycle (%d classes), example path: %s.', $cycle->getSize(), $cycle->toTruncatedShortString());
                $component = hash('sha256', serialize([$memberCanonicals, $heading]));
                $explanation = new SiteExplanation($component, $heading);
                foreach ($cycle->sites as $site) {
                    $findings[] = SiteFinding::of($site, $severity, $explanation);
                }
            }
        }

        return $findings;
    }

    /**
     * @return class-string<CircularDependencyOptions>
     */
    public static function getOptionsClass(): string
    {
        return CircularDependencyOptions::class;
    }

    /**
     * `architecture.circular-dependency` reports the cycle's class count
     * (`$size` — see the emission above) as `metricValue`. Declared
     * `magnitude` / `higher` is a **decision, not a derivation**
     * (ADR 0017): {@see CircularDependencyOptions::getSeverity()}
     * is not monotone in `$size` — a direct two-class cycle is `Error` while a
     * twelve-class cycle is only `Warning`. The declared population ceiling
     * excludes larger cycles before severity is evaluated. Declaring `higher`
     * says a cycle that gains a member is worse debt, independent of that severity ladder; it
     * does not change the rule's own cutoff, which stays exactly as
     * configured.
     *
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [
            self::NAME => ChannelDeclaration::magnitude(WorseDirection::Higher, SymbolLevel::Project)->readingRunEvidence()->withGates(
                self::populationGate('max-cycle-size', self::NAME, SymbolLevel::Project, 'cycle', self::ruleValueThreshold('max-cycle-size', '<=', 'max-cycle-size', true), 'The cycle exceeds the configured population ceiling.'),
            ),
            SiteFinding::CHANNEL => ChannelDeclaration::aggregateSite()->describedAs('Dependency site inside a class cycle.')->withGates(
                self::populationGate('max-cycle-size', SiteFinding::CHANNEL, SymbolLevel::Class_, 'cycle', self::ruleValueThreshold('max-cycle-size', '<=', 'max-cycle-size', true), 'The cycle exceeds the configured population ceiling.'),
            ),
        ];
    }
}
