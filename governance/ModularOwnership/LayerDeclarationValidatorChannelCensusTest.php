<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\ModularOwnership;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\LayerDeclarationValidator;

final class LayerDeclarationValidatorChannelCensusTest extends TestCase
{
    #[Test]
    public function itDeclaresTheLayerAndViewValidationChannels(): void
    {
        self::assertSame(
            [
                'architecture.coverage-gap',
                'architecture.unreachable-layer',
                'architecture.potential-shadow',
                'architecture.empty-template',
                'architecture.pending-layer-matched',
                'architecture.view-refinement',
                'architecture.required-root',
            ],
            array_keys(LayerDeclarationValidator::channelDeclarations()),
        );
    }
}
