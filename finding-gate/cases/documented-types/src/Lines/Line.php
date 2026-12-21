<?php

declare(strict_types=1);

namespace Corpus\DocumentedTypes\Lines;

use Corpus\DocumentedTypes\Orders\Order;

final class Line
{
    public ?Order $order = null;
}
