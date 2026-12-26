<?php

declare(strict_types=1);

namespace Qualimetrix\Manual\Contract;

/**
 * The name of an entry inside a catalog, such as `complexity.ccn` of `rule`.
 * The part `NAME` stands for a name that the project chooses, as in
 * `architecture.views.NAME.refines`.
 */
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
        return preg_match('/^' . $this->pattern() . '$/', self::normalized($name)) === 1;
    }

    /** `exposes` and `layers.exposes` are ends of `architecture.layers.exposes`. */
    public function endsWith(string $name): bool
    {
        return str_ends_with(self::normalized($this->name), '.' . self::normalized($name));
    }

    private function pattern(): string
    {
        return implode('\.', array_map(
            static fn(string $part): string => $part === 'NAME' ? '[^.]+' : preg_quote(self::normalized($part), '/'),
            explode('.', $this->name),
        ));
    }
}
