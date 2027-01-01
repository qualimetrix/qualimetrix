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
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot\RootObligations;

final readonly class LayerDeclarationOptions implements DocumentRuleOptionsInterface, PolicyOptionsInterface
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
        $disabled = $config->projectPolicy()->boolean('enabled', true) ? null : 'The project disabled layer declaration checks.';
        return new self($config->boolean('enabled', true), RootObligations::resolve($project, $effective, $disabled));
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
