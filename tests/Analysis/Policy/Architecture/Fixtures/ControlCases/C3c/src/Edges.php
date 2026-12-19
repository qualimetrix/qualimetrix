<?php

declare(strict_types=1);

namespace App\Orders\Codes;

final class Code {}

namespace App\Orders;

final class Order
{
    public \External\Port $value0;
}

namespace App\Other;

enum Status
{
    case Open;
}
