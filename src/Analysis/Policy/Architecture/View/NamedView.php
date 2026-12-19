<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

/** Settings authored only under architecture.views.<name>, including an explicit "default". */
final readonly class NamedView
{
    public function __construct(
        public string $name,
        public bool $acyclic = true,
        public ?string $refines = null,
    ) {}
}
