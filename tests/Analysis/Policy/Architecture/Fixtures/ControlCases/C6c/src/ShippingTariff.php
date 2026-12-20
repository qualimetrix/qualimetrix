<?php

declare(strict_types=1);

namespace App\Shipping;

use App\Orders\SurchargeRule;

final class TariffPolicy
{
    public SurchargeRule $surcharge;
}
