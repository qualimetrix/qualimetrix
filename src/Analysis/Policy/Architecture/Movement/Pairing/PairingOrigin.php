<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing;

enum PairingOrigin: string
{
    case Direct = 'direct';
    case Indirect = 'indirect';
}
