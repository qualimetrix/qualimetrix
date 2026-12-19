<?php

declare(strict_types=1);

namespace App\Billing;

final class Amount {}


final class Rate
{
    public \App\Orders\Cart $value0;
}

namespace App\Orders;

final class Cart {}


final class Checkout
{
    public \App\Shipping\Parcel $value0;
}

namespace App\Shipping;

final class Parcel {}


final class Fee
{
    public \App\Billing\Amount $value0;
}
