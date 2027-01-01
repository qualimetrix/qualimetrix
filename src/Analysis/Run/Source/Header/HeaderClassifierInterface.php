<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Source\Header;

/** Opt in only when the first BYTES bytes fully determine the ordinary filter's answer. */
interface HeaderClassifierInterface
{
    public const int BYTES = 2048;

    public function classifyHeader(string $header): bool;
}
