<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate;

use PhpParser\Node\AttributeGroup;
use Qualimetrix\Core\Ast\ResolvedName;
use Qualimetrix\Core\Symbol\PhpBuiltinClassRegistry;

/**
 * Whether a member is marked for code outside its class: an ORM, a message bus or a validator
 * finds the member by its attribute and reads, writes or calls it by reflection.
 *
 * PHP's own attributes do not count: they instruct the engine, and no library uses the member
 * because of them.
 */
final class ForeignAttribute
{
    /** @param array<AttributeGroup> $groups */
    public static function marks(array $groups): bool
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                $class = ResolvedName::className($attribute->name);
                if ($class === null || !PhpBuiltinClassRegistry::isBuiltin($class)) {
                    return true;
                }
            }
        }

        return false;
    }
}
