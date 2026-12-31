<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Efferent;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitAudit;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;

final readonly class EfferentLimitValidator implements ConfigurationValidatorInterface
{
    public function __construct(private EfferentOptions $options) {}

    public static function producerRuleName(): string
    {
        return EfferentRule::NAME;
    }

    public static function shape(): ChannelShape
    {
        return EfferentRule::SHAPE;
    }

    public static function channelDeclarations(): array
    {
        return [EfferentRule::UNMATCHED => self::audit()->declaration()];
    }

    public function validate(AnalysisContext $context): array
    {
        return $this->options->namespaceLimitsEnabled()
            ? self::audit()->findings($context, $this->options->namespace->limits)
            : [];
    }

    private static function audit(): LimitAudit
    {
        return new LimitAudit(self::producerRuleName(), EfferentRule::UNMATCHED);
    }
}
