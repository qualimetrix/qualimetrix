<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\Coupling\Cbo;

use Qualimetrix\Analysis\Evidence\Coupling\NamespaceLimit\LimitAudit;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\ConfigurationValidatorInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;

final readonly class CboLimitValidator implements ConfigurationValidatorInterface
{
    public function __construct(private CboOptions $options) {}

    public static function producerRuleName(): string
    {
        return CboRule::NAME;
    }

    public static function shape(): ChannelShape
    {
        return CboRule::SHAPE;
    }

    public static function channelDeclarations(): array
    {
        return [CboRule::UNMATCHED => self::audit()->declaration()];
    }

    public function validate(AnalysisContext $context): array
    {
        return $this->options->namespaceLimitsEnabled()
            ? self::audit()->findings($context, $this->options->namespace->limits)
            : [];
    }

    private static function audit(): LimitAudit
    {
        return new LimitAudit(self::producerRuleName(), CboRule::UNMATCHED);
    }
}
