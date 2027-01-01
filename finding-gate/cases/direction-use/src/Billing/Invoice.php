<?php

declare(strict_types=1);

namespace Corpus\Billing;

use Corpus\Receipts\Receipt;

final class Invoice
{
    public function __construct(public readonly Receipt $receipt) {}
}
