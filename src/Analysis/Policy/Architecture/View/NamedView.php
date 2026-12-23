<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

/** Settings authored only under architecture.views.<name>, including an explicit "default". */
final readonly class NamedView
{
    public static function validName(string $name): bool
    {
        return preg_match('/\A[a-z][a-z0-9-]*\z/', $name) === 1;
    }

    public function __construct(
        public string $name,
        public bool $acyclic = true,
        public ?string $refines = null,
    ) {}
}
