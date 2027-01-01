<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\DirectionUse;

use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelShape;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Rule\AbstractRule;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;

/** Every direction verdict belongs to the project validator. */
final class DirectionUseRule extends AbstractRule
{
    public const string NAME = ArchitectureChannels::DIRECTION_USE;
    public const string DESCRIPTION = 'Requires an eligible dependency for each selected layer direction and reports obsolete reserves.';
    public const string DOCS_PAGE = 'rules/architecture/dependencies.md';
    public const int REMEDIATION_MINUTES = 15;
    public const ChannelShape SHAPE = ChannelShape::Occurrence;

    public static function getOptionsClass(): string
    {
        return DirectionUseOptions::class;
    }

    /** @return array{} */
    public static function channelDeclarations(): array
    {
        return [];
    }

    public function analyze(AnalysisContext $context): array
    {
        return [];
    }
}
