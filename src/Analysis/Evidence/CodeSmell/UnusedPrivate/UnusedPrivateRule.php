<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use LogicException;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;

use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolType;

/**
 * Detects unused private methods, properties, and constants.
 *
 * Private members that are declared but never referenced within the same class
 * are dead code and should be removed. A member marked with an attribute that is
 * not PHP's own is used from outside, by reflection, and is not reported.
 *
 * Limitations:
 * - Dynamic access ($this->$name) is not detected
 * - A dead member with such an attribute is not reported; a member mapped in XML or a docblock still is
 * - Traits are not analyzed; a class using a trait that was not read is not judged when a member is left over
 * - If __get/__set exist, private properties are not flagged
 * - If __call/__callStatic exist, private methods are not flagged
 */
final class UnusedPrivateRule extends AbstractRule
{
    public const string NAME = 'code-smell.unused-private';

    public const string DESCRIPTION = 'Detects unused private methods, properties, and constants';
    public const string DOCS_PAGE = 'rules/code-smell.md';

    public const int REMEDIATION_MINUTES = 15;

    public const ChannelShape SHAPE = ChannelShape::Magnitude;
    private const ENTRY_KEYS = [
        MetricName::CODE_SMELL_UNUSED_PRIVATE_METHOD => 'Unused private method',
        MetricName::CODE_SMELL_UNUSED_PRIVATE_PROPERTY => 'Unused private property',
        MetricName::CODE_SMELL_UNUSED_PRIVATE_CONSTANT => 'Unused private constant',
    ];

    public function analyze(AnalysisContext $context): array
    {
        if (!$this->options->isEnabled()) {
            return [];
        }

        $findings = [];
        $populationDeclaration = self::channelDeclarations()[self::NAME];

        foreach ($context->metrics->allClassDeclarations() as $classInfo) {
            $findings = [...$findings, ...$this->findingsForDeclaration($classInfo, $context, $populationDeclaration)];
        }

        return $findings;
    }

    /**
     * @return list<Finding>
     */
    private function findingsForDeclaration(SymbolInfo $classInfo, AnalysisContext $context, ChannelDeclaration $populationDeclaration): array
    {
        $subject = $classInfo->subject ?? throw new LogicException('Unused private findings require an exact class subject');
        $declaration = $subject->declarationPath() ?? throw new LogicException('Unused private findings require a declaration subject');
        $metrics = $this->admittedMetrics($context, $subject, $populationDeclaration, static fn(MetricBag $metrics): array => [GateInput::metrics('published-value', $metrics)], [GateInput::kind('class-coordinate', $declaration->logical->getType())], level: SymbolLevel::Class_);
        if ($metrics === null) {
            return [];
        }
        $total = (int) $metrics->get(MetricName::CODE_SMELL_UNUSED_PRIVATE_TOTAL);
        if ($total === 0) {
            return [];
        }

        $findings = [];
        foreach (self::ENTRY_KEYS as $entryKey => $label) {
            foreach ($metrics->entries($entryKey) as $entry) {
                $line = (int) $entry['line'];

                $findings[] = new Finding(
                    location: new Location($classInfo->file, $line, precise: true),
                    subject: $subject,
                    symbolPath: $declaration->logical,
                    ruleName: $this->getName(),
                    code: $this->getName(),
                    message: $this->entryMessage($label, $entry),
                    severity: Severity::Warning,
                    metricValue: $total,
                    recommendation: 'Remove the unused symbol to reduce dead code.',
                );
            }
        }

        return $findings;
    }

    /**
     * @param array<string, scalar> $entry
     */
    private function entryMessage(string $label, array $entry): string
    {
        return isset($entry['name']) ? \sprintf('%s `%s`', $label, (string) $entry['name']) : $label;
    }

    public static function getOptionsClass(): string
    {
        return UnusedPrivateOptions::class;
    }

    /**
     * `code-smell.unused-private` is declared `magnitude` / `higher` as a
     * **decision, not a derivation** (ADR 0017) — the same
     * class of decision as `architecture.circular-dependency`. There is no
     * gating threshold comparison to read a direction from (the rule fires
     * on any nonzero `$total`, and severity is the fixed constant
     * `Severity::Warning`; {@see UnusedPrivateOptions::getSeverity()} exists
     * but is never called), but a threshold is not what establishes
     * direction — the meaning of the measured value does. `$total` is a
     * count of unused private members for the class, and more unused
     * private members is unambiguously worse debt, independent of whether
     * anything currently gates on it.
     *
     * Quirk worth pinning: every `Finding` in the group reports the
     * *same* class-wide `$total` (see the emission in {@see analyze()}) —
     * a class with three unused private members emits three findings
     * that each report `metricValue: 3`. Under the ceiling, `count` and
     * `magnitudes` therefore move together for this channel: redundant,
     * not wrong.
     *
     * @return array<string, ChannelDeclaration>
     */
    public static function channelDeclarations(): array
    {
        return [
            self::NAME => self::judgingHigher(
                [MetricName::CODE_SMELL_UNUSED_PRIVATE_TOTAL],
                SymbolLevel::Class_,
            )->withGates(
                self::populationGate('class-coordinate', self::NAME, SymbolLevel::Class_, 'declaration', self::kindIn('class-coordinate', [SymbolType::Class_]), 'The subject is outside the declared symbol coordinate.'),
                self::populationGate('published-value', self::NAME, SymbolLevel::Class_, 'declaration', self::keyPresent('published-value', [MetricName::CODE_SMELL_UNUSED_PRIVATE_TOTAL], absenceBoundaries: [MetricName::DESIGN_IS_INTERFACE => 1, MetricName::DESIGN_IS_TRAIT => 1]), 'The rule metric was not published.'),
            ),
        ];
    }
}
