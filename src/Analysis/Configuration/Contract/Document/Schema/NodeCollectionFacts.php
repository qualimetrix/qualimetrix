<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Contract\Document\Schema;

final readonly class NodeCollectionFacts
{
    public function __construct(public BareElementPolicy $bareElement = BareElementPolicy::ListOnly) {}

    /** Whether one element written without its list is read as a list of one. */
    public function admitsBareElement(): bool
    {
        return $this->bareElement === BareElementPolicy::SingleAllowed;
    }

    public function describe(): string
    {
        return $this->admitsBareElement() ? 'a list or one element' : 'a list';
    }
}
