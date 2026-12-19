<?php

declare(strict_types=1);

namespace App\Orders;

final class A
{
    public B $next;
}

final class B
{
    public A $next;
    public C $outbound;
}

final class C
{
    public D $next;
}

final class D
{
    public C $next;
    public A $return;
}
