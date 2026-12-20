<?php

declare(strict_types=1);

namespace Corpus\DocumentedTypes\Orders;

use Corpus\DocumentedTypes\Lines\Line as Item;

final class Order
{
    /** @param array{first: Item, rest: list<Item>} $items */
    public function first(array $items): Item
    {
        return $items['first'] ?? new Item();
    }
}
