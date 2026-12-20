<?php

declare(strict_types=1);

namespace App\Billing;

final class A
{
    public \App\Orders\F $first;
}

final class C
{
    public \App\Orders\D $other;
}

final class Amount {}

namespace App\Orders;

final class Checkout
{
    public \App\Billing\Amount $amount;
}

final class B {}

final class D {}

final class F {}
