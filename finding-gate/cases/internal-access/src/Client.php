<?php

declare(strict_types=1);

namespace Corpus\Access;

final class Client
{
    public function create(): object
    {
        return new Service();
    }
}
