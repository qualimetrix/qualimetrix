<?php

declare(strict_types=1);

namespace App\Billing;

final class TariffPolicy
{
    public \App\Orders\SurchargeRule $value0;
}


final class Amount {}


final class Discounts
{
    public \App\Orders\Channel $value0;
}

namespace App\Orders;

final class Checkout
{
    public \App\Billing\Amount $value0;
}


final class SurchargeRule {}


final class Channel {}
