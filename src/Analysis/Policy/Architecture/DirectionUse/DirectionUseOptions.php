<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\DirectionUse;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Finding\Contract\Configuration\PolicyOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Finding\Contract\Rule\DocumentRuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\EnablementOptionsTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Severity;

final readonly class DirectionUseOptions implements DocumentRuleOptionsInterface, PolicyOptionsInterface
{
    use EnablementOptionsTrait;

    /** @param list<PolicyObligation> $obligations */
    public function __construct(public bool $enabled = true, private array $obligations = []) {}

    public static function sectionKey(): string
    {
        return 'architecture';
    }

    public static function fromDocument(ResolvedRuleOptionValues $config, ?ResolvedValueInterface $project, ?ResolvedValueInterface $effective): self
    {
        $enabled = $config->boolean('enabled', true);
        $disabled = $enabled && !$config->projectPolicy()->boolean('enabled', true);
        $reason = $disabled ? 'The project disabled direction checks.' : null;
        return new self($enabled, DirectionObligations::resolve($project, $effective, $reason));
    }

    public function policyObligations(): array
    {
        return $this->obligations;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return null;
    }
}
