<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

/** The evidence required from every file, including sequential replacements. */
enum CollectionMode: string
{
    case Full = 'full';
    case Declarations = 'declarations';
}
