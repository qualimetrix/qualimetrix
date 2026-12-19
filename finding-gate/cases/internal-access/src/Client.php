<?php

declare(strict_types=1);

namespace Corpus\Access;

final class Client
{
    public function create(): void
    {
        new Service();
    }
}
