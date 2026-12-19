<?php

declare(strict_types=1);

namespace App\Billing;

final class TariffPolicy
{
    public \App\Orders\SurchargeRule $value0;
}


final class Amount {}

namespace App\Orders;

final class Checkout
{
    public \App\Billing\Amount $value0;
}


final class SurchargeRule {}


final class Delivery
{
    public \App\Shipping\Parcel $value0;
}

namespace App\Shipping;

final class Parcel {}


final class Fee
{
    public \App\Orders\SurchargeRule $value0;
}
