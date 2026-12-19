<?php

declare(strict_types=1);

namespace App\Orders;

final class Checkout
{
    public \App\Billing\Contract\AmountQuery $value0;
}

namespace App\Billing\Contract;

final class AmountQuery {}

namespace App\Billing;

final class Calculator
{
    public \App\Orders\Contract\CartQuery $value0;
}

namespace App\Orders\Contract;

final class CartQuery {}
