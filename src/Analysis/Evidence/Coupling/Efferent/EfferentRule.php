<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Efferent;

use LogicException;
use Qualimetrix\Analysis\Evidence\Coupling\TopDependencies;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Population\GateInput;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\HierarchicalRuleInterface;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolType;

/**
 * Limits outgoing dependencies alone, so that a project can accept a popular
 * class and still refuse one that starts to depend on everything.
 *
 * A class is judged on `coupling.ce`, a namespace on `coupling.ce-own`. Both
 * count classes: splitting a neighbouring namespace does not move them.
 */
final class EfferentRule extends AbstractRule implements HierarchicalRuleInterface
{
    public const string NAME = 'coupling.ce';
    public const string UNMATCHED = 'coupling.unmatched-ce-limit';

    public const string DESCRIPTION = 'Limits outgoing dependencies (Ce) of classes and namespaces on request';
    public const string DOCS_PAGE = 'rules/coupling.md';

    public const int REMEDIATION_MINUTES = 45;

    public const ChannelShape SHAPE = ChannelShape::Magnitude;

    /** @return list<SymbolLevel> */
    public function getSupportedLevels(): array
    {
        return [SymbolLevel::Class_, SymbolLevel::Namespace_];
    }

    /** @return list<Finding> */
    public function analyze(AnalysisContext $context): array
    {
        return [
            ...$this->analyzeLevel(SymbolLevel::Class_, $context),
            ...$this->analyzeLevel(SymbolLevel::Namespace_, $context),
        ];
    }

    /** @return list<Finding> */
    public function analyzeLevel(SymbolLevel $level, AnalysisContext $context): array
    {
        if (!$this->options instanceof EfferentOptions || !$this->options->isLevelEnabled($level)) {
            return [];
        }

        $declaration = self::channelDeclarations()[self::NAME];
        $findings = [];
        if ($level === SymbolLevel::Class_) {
            foreach ($context->metrics->allClassDeclarations() as $info) {
                $findings[] = $this->classFinding($info, $context, $this->options->class, $declaration);
            }
        } else {
            foreach ($context->metrics->all(SymbolLevel::Namespace_) as $info) {
                $findings[] = $this->namespaceFinding($info, $context, $this->options->namespace, $declaration);
            }
            $audit = EfferentOptions::audit(self::NAME, self::UNMATCHED);
            array_push($findings, ...$audit->findings($context, $this->options->namespace->limits, self::channelDeclarations()[self::UNMATCHED]));
        }

        return array_values(array_filter($findings));
    }

    /** @return class-string<EfferentOptions> */
    public static function getOptionsClass(): string
    {
        return EfferentOptions::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [
            self::NAME => self::judgingNamespaceControl(
                MetricName::COUPLING_CE_OWN,
                [MetricName::COUPLING_CE, MetricName::COUPLING_CE_OWN],
                SymbolLevel::Class_,
                SymbolLevel::Namespace_,
            )->withGates(
                self::populationGate('class-coordinate', self::NAME, SymbolLevel::Class_, 'declaration', self::kindIn('class-coordinate', [SymbolType::Class_]), 'The subject is outside the class coordinate.'),
                self::populationGate('class-ce', self::NAME, SymbolLevel::Class_, 'declaration', self::keyPresent('class-ce', [MetricName::COUPLING_CE]), 'Class Ce was not published.'),
                self::populationGate('own-types', self::NAME, SymbolLevel::Namespace_, 'namespace', self::keyThreshold('own-types', [MetricName::SIZE_CLASS_COUNT, MetricName::SIZE_TRAIT_COUNT, MetricName::SIZE_INTERFACE_COUNT, MetricName::SIZE_ENUM_COUNT], '>', 0, 'zero', true), 'The namespace declares no type of its own.'),
                self::populationGate('own-ce', self::NAME, SymbolLevel::Namespace_, 'namespace', self::keyPresent('own-ce', [MetricName::COUPLING_CE_OWN]), 'Own Ce was not published.'),
            ),
            self::UNMATCHED => self::namespaceLimitAudit(self::UNMATCHED, self::NAME),
        ];
    }

    private function classFinding(SymbolInfo $info, AnalysisContext $context, ClassEfferentOptions $options, ChannelDeclaration $declaration): ?Finding
    {
        $subject = $info->subject ?? throw new LogicException('Ce class findings require an exact class declaration subject');
        $metrics = $context->metrics->getSubject($subject);
        if (!$this->admitSubject($context, $subject, $declaration, (static function () use ($subject, $metrics): iterable {
            yield GateInput::kind('class-coordinate', $subject->toSymbolPath()->getType());
            yield GateInput::metrics('class-ce', $metrics);
        })(), SymbolLevel::Class_)) {
            return null;
        }

        $options = $this->getEffectiveOptions($context, $options, $subject);
        $ce = (int) $metrics->require(MetricName::COUPLING_CE);

        return $this->thresholdFinding($info, $ce, $options->getSeverity($ce), ['warning' => $options->warning, 'error' => $options->error], static function (int|float $threshold) use ($ce, $subject, $context): array {
            $top = TopDependencies::of($subject->toSymbolPath(), $context);

            return [
                \sprintf('Class depends on %s (Ce: %d, threshold: %d)', self::classes($ce), $ce, $threshold),
                'The graph groups declarations by class name.' . ($top === '' ? '' : ' ' . $top . '.'),
            ];
        });
    }

    private function namespaceFinding(SymbolInfo $info, AnalysisContext $context, NamespaceEfferentOptions $options, ChannelDeclaration $declaration): ?Finding
    {
        $subject = $info->subject ?? MetricSubject::aggregate($info->symbolPath);
        $configured = $options;
        $options = $configured->forNamespace($info->symbolPath->namespace ?? '');
        $context->limitWatch()?->observation?->recordBand(self::NAME, $subject, $options ?? $configured);
        if ($options === null) {
            return null;
        }
        $metrics = $context->metrics->get($info->symbolPath);
        if (!$this->admitSubject($context, $subject, $declaration, (static function () use ($metrics): iterable {
            yield GateInput::metrics('own-types', $metrics);
            yield GateInput::metrics('own-ce', $metrics);
        })(), SymbolLevel::Namespace_, 'namespace')) {
            return null;
        }

        $ce = (int) $metrics->require(MetricName::COUPLING_CE_OWN);
        $options = $this->getEffectiveOptions($context, $options, $subject);

        $severity = $options->getSeverity($ce);
        $context->compared(self::NAME, $subject, $severity);

        return $this->thresholdFinding(new SymbolInfo($subject, $info->file, $info->line), $ce, $severity, ['warning' => $options->warning, 'error' => $options->error], static fn(int|float $threshold): array => [
            \sprintf('Namespace depends on %s outside it (Ce: %d, threshold: %d)', self::classes($ce), $ce, $threshold) . $options->suffix(),
            'Only declarations in this namespace contribute. Subnamespaces count as outside.',
        ]);
    }

    private static function classes(int $count): string
    {
        return $count === 1 ? '1 class' : $count . ' classes';
    }

    /**
     * Declared, never inferred from the options class: `@qmx-threshold` can
     * retune this rule. See
     * {@see \Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdOverrideSupportReader}.
     */
    public const bool SUPPORTS_THRESHOLD_OVERRIDE = true;
}
