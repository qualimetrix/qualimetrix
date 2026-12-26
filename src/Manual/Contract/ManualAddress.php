<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Contract;

/** The name of an entry inside a catalog, such as `complexity.ccn` of `rule`. */
final readonly class ManualAddress
{
    public function __construct(
        public Catalog $catalog,
        public string $name,
    ) {}

    /** The one spelling of `failOn`, `fail_on` and `fail-on`; a leading `@` is ignored. */
    public static function normalized(string $name): string
    {
        $kebab = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', ltrim($name, '@'));

        return strtolower(str_replace('_', '-', $kebab));
    }

    public function names(string $name): bool
    {
        return self::normalized($this->name) === self::normalized($name);
    }
}
