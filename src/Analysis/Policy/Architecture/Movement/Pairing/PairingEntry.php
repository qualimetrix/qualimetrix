<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;

final readonly class PairingEntry
{
    public function __construct(
        public ClassLikeDeclaration $head,
        public PairingBasis $basis,
        public PairingOrigin $origin,
        public ?ClassLikeDeclaration $base = null,
    ) {}
}
