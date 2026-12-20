<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\CheckScope\Movement;

use Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel;
use Qualimetrix\Analysis\Finding\Contract\RulePublicationInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitectureChannels;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerAssignmentInspectorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Core\Symbol\SymbolLevel;

final readonly class MovementDemand
{
    public function __construct(
        private RulePublicationInterface $publication,
        private LayerAssignmentInspectorInterface $layers,
    ) {}

    public function selection(): ?MovementSelection
    {
        if (!$this->layers->hasDeclaredLayers()) {
            return null;
        }
        $publication = $this->publication->publication();
        $active = static fn(string $code): bool => $publication->publishes($code, new FindingChannel($code), SymbolLevel::Class_);
        $moves = $active(ArchitectureChannels::MEMBERSHIP_CHANGE);
        $new = $active(ArchitectureChannels::NEW_DECLARATION);

        return match (true) {
            $moves && $new => MovementSelection::Both,
            $moves => MovementSelection::Moves,
            $new => MovementSelection::NewDeclarations,
            default => null,
        };
    }
}
