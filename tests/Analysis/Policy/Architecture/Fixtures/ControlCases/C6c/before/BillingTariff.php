<?php

declare(strict_types=1);

namespace App\Billing;

use App\Orders\SurchargeRule;

final class TariffPolicy
{
    public SurchargeRule $surcharge;
}
