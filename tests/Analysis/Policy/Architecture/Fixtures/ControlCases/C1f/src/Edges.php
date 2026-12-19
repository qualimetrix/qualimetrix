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
