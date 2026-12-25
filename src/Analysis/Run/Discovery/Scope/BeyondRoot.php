<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Scope;

use Qualimetrix\Core\Path\AbsolutePath;

/** What the walk saw of declared targets that have no project-relative path. */
final readonly class BeyondRoot
{
    /** @param int $missingFiles Regular PHP files, which no run over this project can select */
    public function __construct(
        public ?AbsolutePath $unlistable = null,
        public int $missingFiles = 0,
    ) {}
}
