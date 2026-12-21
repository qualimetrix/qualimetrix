<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Movement;

enum MovementSelection
{
    case Moves;
    case NewDeclarations;
    case Both;
}
