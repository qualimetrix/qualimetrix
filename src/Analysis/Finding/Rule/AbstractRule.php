<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Rule;

use Closure;
use InvalidArgumentException;
use LogicException;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\LevelOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\ThresholdAwareOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Finding\Contract\ThresholdCrossing;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;

/**
 * Base class for all analysis rules.
 *
 * Provides common functionality and protected access to options.
 * Validates that the options instance matches the expected class from getOptionsClass().
 */
/**
 * @qmx-threshold coupling.cbo 62 -- CBO counts concrete rules inheriting this base alongside its dependencies for option validation, channel identity and threshold findings. Review new dependencies here to keep these invariants shared.
 */
abstract class AbstractRule implements RuleInterface
{
    use RulePopulationAdmission;
    use RulePopulationDeclarations;
    /**
     * Never the real answer for any concrete rule — every subclass reachable
     * from a container declares its own `SHAPE`, directly or
     * through one of the three shared abstract bases
     * ({@see \Qualimetrix\Analysis\Evidence\CodeSmell\AbstractCodeSmellRule},
     * {@see \Qualimetrix\Analysis\Evidence\Security\DirectSinks\AbstractSecurityPatternRule},
     * {@see \Qualimetrix\Analysis\Evidence\Design\TypeCoverage\AbstractTypeCoverageRule}).
     * `ChannelDeclarationCompilerPass` refuses a rule class whose `SHAPE`
     * constant resolves to this one — the same "declaring class" check
     * {@see \Qualimetrix\Analysis\Finding\Contract\Rule\RuleDocsPageReader}
     * already applies to an omitted `DOCS_PAGE`, aimed at a constant instead
     * of a method. This placeholder exists only so `shape()` below has
     * something to bind `static::SHAPE` to; PHP has no abstract class
     * constant to declare the intent directly.
     */
    public const ChannelShape SHAPE = ChannelShape::Occurrence;

    /** Placeholder: concrete rules declare their own metadata. */
    public const string NAME = '';

    public const string DESCRIPTION = '';

    /**
     * Shared by every concrete rule, so that "read the declared shape" is
     * written once instead of once per rule class — {@see UnusedPrivateRule},
     * to name one, repeated exactly this body before this method existed, and
     * `duplication.clone` said so first. A rule expresses its own
     * answer entirely through the `SHAPE` constant it declares; this method
     * never varies.
     */
    public static function shape(): ChannelShape
    {
        return static::SHAPE;
    }

    /**
     * @param RuleOptionsInterface $options Rule options
     */
    public function __construct(
        protected readonly RuleOptionsInterface $options,
    ) {
        $this->populationChannel = new FindingChannel($this->getName());
        $expected = static::getOptionsClass();
        if (!$options instanceof $expected) {
            throw new InvalidArgumentException(
                \sprintf('Expected %s, got %s', $expected, $options::class),
            );
        }
    }

    public function getName(): string
    {
        return static::NAME;
    }

    public static function getDescription(): string
    {
        return static::DESCRIPTION;
    }

    /**
     * Returns options with `@qmx-threshold` overrides applied for a specific symbol.
     *
     * Use this when the rule needs to read threshold fields from the options
     * (e.g., to build messages or determine which threshold was exceeded).
     *
     * @template T of RuleOptionsInterface|LevelOptionsInterface
     *
     * @param T $options The options to apply overrides to
     * @param MetricSubject $subject Exact or aggregate subject under evaluation
     *
     * @return T
     */
    protected function getEffectiveOptions(
        AnalysisContext $context,
        RuleOptionsInterface|LevelOptionsInterface $options,
        MetricSubject $subject,
    ): RuleOptionsInterface|LevelOptionsInterface {
        $override = $context->getThresholdOverride($this->getName(), $subject);

        if (!$options instanceof ThresholdAwareOptionsInterface) {
            return $options;
        }
        if ($override !== null) {
            $options = $options->withOverride($override->warning, $override->error);
        }
        $context->limitWatch()?->recordLimit($this->getName(), $subject, $options->boundaries());
        $context->limitWatch()?->observation?->recordBand($this->getName(), $subject, $options);

        return $options;
    }

    /**
     * Returns the effective severity for a metric value, applying `@qmx-threshold` overrides.
     *
     * Rules should call this instead of $options->getSeverity() directly to support
     * per-symbol threshold overrides via `@qmx-threshold` annotations.
     *
     * @param RuleOptionsInterface|LevelOptionsInterface $options The options to use for severity check
     * @param MetricSubject $subject Exact or aggregate subject under evaluation
     * @param int|float $value The metric value to check
     */
    protected function getEffectiveSeverity(
        AnalysisContext $context,
        RuleOptionsInterface|LevelOptionsInterface $options,
        MetricSubject $subject,
        int|float $value,
    ): ?Severity {
        $effectiveOptions = $this->getEffectiveOptions($context, $options, $subject);

        return $effectiveOptions->getSeverity($value);
    }

    /**
     * @param array{warning: int|float, error: int|float} $band
     * @param Closure(int|float, ThresholdCrossing): array{string, ?string} $wording
     */
    protected function thresholdFinding(SymbolInfo $info, int|float $value, ?Severity $severity, array $band, Closure $wording): ?Finding
    {
        if ($severity === null) {
            return null;
        }
        $subject = $info->subject ?? throw new LogicException('Threshold findings require an exact declaration subject');
        $threshold = $band[$severity === Severity::Error ? 'error' : 'warning'];
        [$message, $recommendation] = $wording($threshold, ThresholdCrossing::of($value, $threshold));

        return new Finding(
            location: new Location($info->file, $info->line),
            subject: $subject,
            symbolPath: $subject->toSymbolPath(),
            ruleName: $this->getName(),
            code: $this->getName(),
            message: $message,
            severity: $severity,
            metricValue: $value,
            recommendation: $recommendation,
            threshold: $threshold,
        );
    }
}
