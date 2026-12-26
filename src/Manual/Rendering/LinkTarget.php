<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Rendering;

/** Where links between pages lead in one kind of output. */
interface LinkTarget
{
    /** The text that replaces the address of the link. */
    public function addressOf(PageLink $link): string;

    /** Whether the addresses name anchors, which the text then has to show. */
    public function usesAnchors(): bool;
}
