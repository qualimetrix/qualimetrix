<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerViolation;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\Attribute\CliAlias;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceWalk;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;

/** Reports forbidden dependency edges against the prepared layer policy. */
#[CliAlias('layer-violation', 'enabled')]
#[CliAlias('layer-violation-severity', 'severity')]
final class LayerViolationRule extends AbstractRule
{
    public const string NAME = ArchitectureChannels::PRODUCER_RULE_NAME;

    public const string DESCRIPTION = 'Checks dependencies between declared layers against the allow list. For class cycles, see architecture.circular-dependency.';
    public const string DOCS_PAGE = 'rules/architecture.md';

    public const int REMEDIATION_MINUTES = 15;

    public const ChannelShape SHAPE = ChannelShape::Occurrence;

    /**
     * The collector is injected by {@see \Qualimetrix\Infrastructure\DependencyInjection\RuleCatalog\RuleOptionsCompilerPass::resolveExtraDependencies()}.
     * Rules cannot use plain constructor autowiring (Critical Rule 7) so the
     * compiler-pass injection is the supported flow.
     */
    public function __construct(
        RuleOptionsInterface $options,
        private readonly LayerEvidenceCollector $evidence,
    ) {
        parent::__construct($options);
    }

    /**
     * @return class-string<LayerViolationOptions>
     */
    public static function getOptionsClass(): string
    {
        return LayerViolationOptions::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [self::NAME => EdgeEvidenceWalk::channelDeclaration(self::NAME)];
    }

    /** @return list<Finding> */
    public function analyze(AnalysisContext $context): array
    {
        \assert($this->options instanceof LayerViolationOptions);

        if (!$this->options->isEnabled()) {
            return [];
        }

        return LayerViolationFinding::forViews($context, $this->evidence->collect($context), self::NAME, $this->options->severity);
    }
}
