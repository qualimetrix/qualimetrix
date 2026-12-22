<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Ledger;

/** The only accepted image before populated histories are supported. */
final class LedgerImage
{
    public static function initial(string $generation): string
    {
        $body = "qmx-ledger-v1\n{$generation}\n0\n";

        return $body . hash('sha256', $body) . "\n";
    }
}
