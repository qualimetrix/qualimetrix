<?php

declare(strict_types=1);

namespace App\Billing;

#[\App\Orders\Marker(\App\Orders\Cart::class)]
final class Amount extends \App\Orders\Base implements \App\Orders\Port
{
    public \App\Orders\Cart $cart;

    public function cart(): \App\Orders\Cart
    {
        return $this->cart;
    }
}

namespace App\Orders;

class Base {}

interface Port {}

final class Cart {}

#[\Attribute]
final class Marker
{
    public function __construct(public string $name) {}
}
