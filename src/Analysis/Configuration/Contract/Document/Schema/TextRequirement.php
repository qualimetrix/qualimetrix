<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Contract\Document\Schema;

enum TextRequirement
{
    case Any;
    case NonBlank;

    /**
     * What blank text may consist of. Spelled out because PHP 8.6 added the form
     * feed to `trim()`'s default set; the engine and the editor schema must agree
     * on every runtime.
     */
    public const string BLANK_CHARACTERS = " \t\n\r\0\x0B";
}
