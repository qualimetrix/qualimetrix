<?php

declare(strict_types=1);

namespace App\Billing;

final class A
{
    public B $next;
}

final class B
{
    public C $next;
}

final class C
{
    public A $next;
}
