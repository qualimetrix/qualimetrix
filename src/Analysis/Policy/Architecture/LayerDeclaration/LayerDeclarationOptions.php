<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Finding\Contract\Configuration\PolicyOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Population\PolicyObligation;
use Qualimetrix\Analysis\Finding\Contract\Rule\DocumentRuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Contract\Rule\EnablementOptionsTrait;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\ResolvedRuleOptionValues;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootExceptionSites;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootObligations;

final readonly class LayerDeclarationOptions implements DocumentRuleOptionsInterface, PolicyOptionsInterface
{
    use EnablementOptionsTrait;

    public RootExceptionSites $exceptions;

    public function __construct(public bool $enabled = true, private RootObligations $obligations = new RootObligations())
    {
        $this->exceptions = new RootExceptionSites($obligations);
    }

    public static function sectionKey(): string
    {
        return 'architecture';
    }

    public static function fromDocument(ResolvedRuleOptionValues $config, ?ResolvedValueInterface $project, ?ResolvedValueInterface $effective): self
    {
        $enabled = $config->boolean('enabled', true);
        $disabled = $enabled && !$config->projectPolicy()->boolean('enabled', true) ? 'The project disabled layer declaration checks.' : null;
        return new self($enabled, RootObligations::resolve($project, $effective, $disabled));
    }

    /** @return list<PolicyObligation> */
    public function policyObligations(): array
    {
        return $this->obligations->items;
    }

    public function getSeverity(int|float $value): ?Severity
    {
        return null;
    }
}
