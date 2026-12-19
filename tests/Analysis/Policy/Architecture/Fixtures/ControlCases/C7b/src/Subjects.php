<?php

declare(strict_types=1);

namespace App\Billing;

final class Amount {}

namespace App\Orders;

use App\Billing\Amount;

final class Checkout
{
    public Amount $amount;
}

final class SurchargeRule {}
