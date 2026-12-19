<?php

declare(strict_types=1);

namespace Corpus\Groups\Orders;

final class Checkout
{
    public \Corpus\Groups\Billing\Amount $amount;
}

final class Cart {}

namespace Corpus\Groups\Billing;

final class Amount {}

final class Invoice
{
    public \Corpus\Groups\Orders\Cart $cart;
}
