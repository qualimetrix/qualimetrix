<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Design\DataClass;

use LogicException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Population\PopulationIdentity;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\Attribute\CliAlias;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolType;

/**
 * The Data Class criteria compare WOC and WMC with inclusive upper limits.
 *
 * Besides the published `design.woc` value, also reads `complexity.wmc`
 * (the composite gate's other criterion), `size.method-count.total` and
 * `size.property-count` (minMembers gate), and `design.is-readonly`,
 * `design.is-promoted-properties-only`, `design.is-abstract`,
 * `design.is-interface`, `design.is-exception` (exclusion gates). An unknown
 * exception classifier prevents judgement only when exception exclusion is enabled.
 */
#[CliAlias('data-class-woc-threshold', 'wocThreshold')]
#[CliAlias('data-class-wmc-threshold', 'wmcThreshold')]
#[CliAlias('data-class-min-members', 'minMembers')]
#[CliAlias('data-class-exclude-readonly', 'excludeReadonly')]
#[CliAlias('data-class-exclude-promoted-only', 'excludePromotedOnly')]
#[CliAlias('data-class-exclude-exceptions', 'excludeExceptions')]
final class DataClassRule extends AbstractRule
{
    public const string NAME = 'design.data-class';

    public const string DESCRIPTION = 'Checks the Data Class limits for public behavior share (WOC) and complexity (WMC)';
    public const string DOCS_PAGE = 'rules/design.md';

    public const int REMEDIATION_MINUTES = 30;

    public const ChannelShape SHAPE = ChannelShape::Magnitude;

    /**
     * @return list<Finding>
     */
    public function analyze(AnalysisContext $context): array
    {
        return $this->analyzeEligibleClasses($context);
    }

    /**
     * @return list<Finding>
     */
    private function analyzeEligibleClasses(AnalysisContext $context): array
    {
        if (!$this->options instanceof DataClassOptions || !$this->options->isEnabled()) {
            return [];
        }

        $declaration = self::channelDeclarations()[self::NAME];
        $findings = [];

        foreach ($context->metrics->allClassDeclarations() as $classInfo) {
            if ($classInfo->subject === null) {
                continue;
            }
            $finding = $this->evaluateClass($context, $classInfo, $declaration);
            if ($finding !== null) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    private function evaluateClass(AnalysisContext $context, SymbolInfo $classInfo, ChannelDeclaration $declaration): ?Finding
    {
        $subject = $classInfo->subject ?? throw new LogicException('Data class findings require an exact class declaration subject');
        $metrics = null;
        $effectiveOptions = null;
        $inputs = (function () use ($subject, $context, &$metrics, &$effectiveOptions): iterable {
            yield GateInput::kind('logicalKind', $subject->toSymbolPath()->getType());
            $metrics = $context->metrics->getSubject($subject);
            $effectiveOptions = $this->getEffectiveOptions($context, $this->options, $subject);
            \assert($effectiveOptions instanceof DataClassOptions);
            yield from DataClassExclusionCheck::populationInputs($metrics, $effectiveOptions);
            yield GateInput::metrics('woc-present', $metrics);
        })();
        if (!$context->admit(self::NAME, new FindingChannel(self::NAME), SymbolLevel::Class_, PopulationIdentity::subject($subject), $declaration, $inputs)) {
            return null;
        }

        $wocValue = (int) $metrics->require(MetricName::DESIGN_WOC);
        $wmc = $metrics->get(MetricName::COMPLEXITY_WMC);
        $wmcValue = (int) ($wmc ?? 0);

        if ($wocValue > $effectiveOptions->wocThreshold || $wmcValue > $effectiveOptions->wmcThreshold) {
            return null;
        }

        return new Finding(
            location: new Location($classInfo->file, $classInfo->line),
            subject: $subject,
            symbolPath: $subject->toSymbolPath(),
            ruleName: $this->getName(),
            code: self::NAME,
            message: \sprintf(
                'Data Class criteria: WOC %d%% <= %d%%, WMC %s <= %d.',
                $wocValue,
                $effectiveOptions->wocThreshold,
                $wmc === null ? 'unavailable (using 0)' : $wmcValue,
                $effectiveOptions->wmcThreshold,
            ),
            severity: Severity::Warning,
            metricValue: $wocValue,
        );
    }

    /**
     * @return class-string<DataClassOptions>
     */
    public static function getOptionsClass(): string
    {
        return DataClassOptions::class;
    }

    /**
     * `design.data-class` reports WOC (`$wocValue`) as `metricValue` — see
     * the emission above — the only one of the rule's two gating axes that
     * reaches the `Finding`: emission requires the disjunction
     * `$wocValue > $effectiveOptions->wocThreshold ||
     * $wmcValue > $effectiveOptions->wmcThreshold` to be **false**
     * ({@see evaluateClass()}), i.e. `woc <= wocThreshold` (inclusive).
     * Lower WOC on the reported axis is worse — the less of the public
     * interface carries behaviour, with the WMC gate still satisfied, the
     * stronger the Data Class signal. WMC's own gate is unaffected by this
     * declaration: it is not reported and therefore not baselineable on its
     * own terms (a compound rule is
     * baselined only on the axis it actually reports).
     *
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [
            self::NAME => self::judgingLower(
                [MetricName::DESIGN_WOC],
                SymbolLevel::Class_,
            )->withGates(
                self::populationGate('logical-class-kind', self::NAME, SymbolLevel::Class_, 'declaration', self::kindIn('logicalKind', [SymbolType::Class_]), 'Only class declarations are judged.'),
                ...[...DataClassExclusionCheck::populationGates(self::NAME), self::populationGate('woc-present', self::NAME, SymbolLevel::Class_, 'declaration', self::keyPresent('woc-present', [MetricName::DESIGN_WOC]), 'WOC was not published.')],
            ),
        ];
    }

    /**
     * Declared, never inferred from the options class: `@qmx-threshold` can
     * retune this rule. See
     * {@see \Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOverrideSupportReader},
     * which also explains why this is a constant and why it is declared last.
     */
    public const bool SUPPORTS_THRESHOLD_OVERRIDE = true;
}
