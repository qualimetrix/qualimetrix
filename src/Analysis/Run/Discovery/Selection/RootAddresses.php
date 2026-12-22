<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Selection;

/** Recheck every original route, including spellings collapsed by publication. */
final readonly class RootAddresses
{
    /**
     * @param array<string, string> $addresses
     * @param array<string, bool> $links
     */
    public function __construct(
        public array $addresses,
        public array $links,
    ) {}

    public function matchesObservation(): bool
    {
        // Even a readable leaf can require a denied parent for publication.
        return (string) \ini_get('open_basedir') === '' && $this->matches();
    }

    public function matches(): bool
    {
        clearstatcache(true);
        foreach ($this->addresses as $input => $target) {
            if (realpath($input) !== $target) {
                return false;
            }
        }
        foreach ($this->links as $input => $link) {
            if (is_link($input) !== $link) {
                return false;
            }
        }

        return true;
    }
}
