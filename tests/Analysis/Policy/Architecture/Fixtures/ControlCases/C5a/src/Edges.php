<?php

declare(strict_types=1);

namespace App\Orders;

final class Checkout
{
    public \App\Billing\Contract\AmountQuery $value0;
    public \App\Billing\Internal\Calculator $value1;
}

namespace App\Billing\Contract;

final class AmountQuery {}

namespace App\Billing\Internal;

final class Calculator {}
