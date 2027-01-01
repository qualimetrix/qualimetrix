<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Observation;

use Qualimetrix\Analysis\Run\Discovery\EntryInspector;

enum RootRoute
{
    case Ancestor;
    case Subtree;

    /** @param array<string, self> $routes */
    public static function covers(array $routes, string $name): bool
    {
        $inside = ($routes['.'] ?? null) === self::Subtree;
        $prefix = '';
        foreach (explode('/', $name) as $segment) {
            if (EntryInspector::reservedName($segment)) {
                return false;
            }
            if ($inside) {
                continue;
            }
            $prefix = $prefix === '' ? $segment : $prefix . '/' . $segment;
            if (!isset($routes[$prefix])) {
                return false;
            }
            $inside = $routes[$prefix] === self::Subtree;
        }

        return true;
    }
}
