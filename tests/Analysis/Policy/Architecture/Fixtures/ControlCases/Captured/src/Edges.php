<?php

declare(strict_types=1);

namespace App\Shop\Billing;

final class Rate
{
    public \App\Shop\Orders\Cart $cart;
    public \App\Other\Orders\Cart $outside;
}

final class Amount {}

namespace App\Shop\Orders;

final class Cart {}

final class Checkout
{
    public \App\Shop\Billing\Amount $amount;
}

namespace App\Other\Orders;

final class Cart {}
