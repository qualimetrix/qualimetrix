<?php

declare(strict_types=1);

namespace App\Orders;

/** @qmx-ignore architecture.internal-access Accepted port during migration. */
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
    // @qmx-ignore-next-line architecture.group-cycle Accepted second use during migration.
    public \App\Orders\Contract\CartQuery $value1;
}

namespace App\Orders\Contract;

final class CartQuery {}
