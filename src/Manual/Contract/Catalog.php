<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Contract;

/** What an entry of the manual describes. */
enum Catalog: string
{
    case Rule = 'rule';
    case Config = 'config';
    case Command = 'command';
    case Format = 'format';
    case Guide = 'guide';
}
