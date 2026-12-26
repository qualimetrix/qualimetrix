<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Manual;

/** How much of a long entry to print. */
enum Extent
{
    case Excerpt;
    case Whole;
}
