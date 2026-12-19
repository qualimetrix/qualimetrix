<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\InternalAccess;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelDeclaration;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Rule\RuleOptionsInterface;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Observation\EdgeEvidenceWalk;
use Qualimetrix\Analysis\Policy\Architecture\Observation\LayerEvidenceCollector;

final class InternalAccessRule extends AbstractRule
{
    public const string NAME = ArchitectureChannels::INTERNAL_ACCESS;

    public const string DESCRIPTION = 'Checks that allowed cross-layer dependencies use classes exposed by the target layer.';
    public const string DOCS_PAGE = 'rules/architecture.md';

    public const int REMEDIATION_MINUTES = 15;

    public const ChannelShape SHAPE = ChannelShape::Occurrence;

    public function __construct(
        RuleOptionsInterface $options,
        private readonly LayerEvidenceCollector $evidence,
    ) {
        parent::__construct($options);
    }

    /**
     * @return class-string<InternalAccessOptions>
     */
    public static function getOptionsClass(): string
    {
        return InternalAccessOptions::class;
    }

    /** @return array<string, ChannelDeclaration> */
    public static function channelDeclarations(): array
    {
        return [self::NAME => EdgeEvidenceWalk::channelDeclaration(self::NAME)];
    }

    /** @return list<Finding> */
    public function analyze(AnalysisContext $context): array
    {
        \assert($this->options instanceof InternalAccessOptions);

        if (!$this->options->isEnabled()) {
            return [];
        }

        return InternalAccessFinding::forViews($context, $this->evidence->collect($context), self::NAME, $this->options->severity);
    }
}
