<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract;

/** View names and named route bans share this grammar across YAML, records and CLI selectors. */
final class ViewName
{
    public static function valid(string $name): bool
    {
        return preg_match('/\A[a-z][a-z0-9-]*\z/', $name) === 1;
    }
}
