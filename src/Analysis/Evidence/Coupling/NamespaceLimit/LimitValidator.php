<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit;

use LogicException;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;

abstract readonly class LimitValidator implements ConfigurationValidatorInterface
{
    abstract protected static function metric(): LimitMetric;

    public function __construct(private LimitedCoupling $options)
    {
        if ($options->metric !== static::metric()) {
            throw new LogicException(\sprintf(
                'Namespace limit validator for "%s" received options for "%s".',
                self::producerRuleName(),
                $options->metric->value,
            ));
        }
    }

    public static function producerRuleName(): string
    {
        return static::metric()->value;
    }

    public static function shape(): ChannelShape
    {
        return ChannelShape::Magnitude;
    }

    public static function channelDeclarations(): array
    {
        return [static::metric()->audit() => self::audit()->declaration()];
    }

    public function validate(AnalysisContext $context): array
    {
        return $this->options->namespaceLimitsEnabled()
            ? self::audit()->findings($context, $this->options->auditLimits())
            : [];
    }

    private static function audit(): LimitAudit
    {
        return new LimitAudit(self::producerRuleName(), static::metric()->audit());
    }
}
