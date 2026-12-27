<?php

declare(strict_types=1);

namespace Corpus\Billing;

interface Gateway
{
    public function charge(): Payment;
}
