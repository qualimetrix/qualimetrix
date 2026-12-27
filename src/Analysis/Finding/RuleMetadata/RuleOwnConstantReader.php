<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\RuleMetadata;

use LogicException;
use ReflectionClass;
use ReflectionClassConstant;

/**
 * A rule must declare its own metadata constants. An inherited placeholder
 * from a base rule can pass a value check and silently describe the wrong rule.
 */
final class RuleOwnConstantReader
{
    /**
     * @throws LogicException when the class cannot be loaded, declares no
     *                        `$constantName` constant, or the constant it
     *                        exposes is only inherited rather than declared
     *                        on the class itself
     */
    public static function read(string $ruleClass, string $constantName, string $declarationHint): ReflectionClassConstant
    {
        if (!class_exists($ruleClass)) {
            throw new LogicException("Rule class {$ruleClass} does not exist or cannot be autoloaded.");
        }

        $constant = (new ReflectionClass($ruleClass))->getReflectionConstant($constantName);
        if ($constant === false) {
            throw new LogicException("Rule class {$ruleClass} must declare {$declarationHint}.");
        }

        self::requireOwner($constant, $ruleClass);

        return $constant;
    }

    private static function requireOwner(ReflectionClassConstant $constant, string $ruleClass): void
    {
        $declaringClass = $constant->getDeclaringClass()->getName();
        if ($declaringClass !== $ruleClass) {
            throw new LogicException(
                "Rule class {$ruleClass} must declare its own {$constant->getName()} constant rather than inherit one from {$declaringClass}.",
            );
        }
    }
}
