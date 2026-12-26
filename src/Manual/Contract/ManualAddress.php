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
    private const string PLACEHOLDER = 'NAME';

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
        return self::matches(explode('.', $this->name), $name);
    }

    /** `exposes` and `layers.exposes` are ends of `architecture.layers.exposes`. */
    public function endsWith(string $name): bool
    {
        $parts = explode('.', $this->name);
        $count = substr_count($name, '.') + 1;
        $end = \array_slice($parts, -$count);

        // A name of the project says nothing about the key when it comes first.
        return $count < \count($parts) && $end[0] !== self::PLACEHOLDER && self::matches($end, $name);
    }

    /** The name without the placeholder, for comparing how close two names are. */
    public function fixedPart(): string
    {
        return self::normalized(implode('.', array_diff(explode('.', $this->name), [self::PLACEHOLDER])));
    }

    /** @param list<string> $parts */
    private static function matches(array $parts, string $name): bool
    {
        $pattern = implode('\.', array_map(
            static fn(string $part): string => $part === self::PLACEHOLDER ? '[^.]+' : preg_quote(self::normalized($part), '/'),
            $parts,
        ));

        return preg_match('/^' . $pattern . '$/', self::normalized($name)) === 1;
    }
}
