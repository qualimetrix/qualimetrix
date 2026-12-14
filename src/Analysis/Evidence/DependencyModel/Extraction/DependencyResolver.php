<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Extraction;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use Qualimetrix\Core\Ast\ResolvedName;

/**
 * Reads class names annotated by the shared PHP name-resolution pass.
 */
final readonly class DependencyResolver
{
    public function resolve(Name $name): string
    {
        return ResolvedName::className($name)
            ?? throw new LogicException('A special class name must be handled by its owning dependency position');
    }

    /**
     * The class a `new`, `::` or `instanceof` operand names, or null when it is self/static/parent or not
     * statically decidable. A string literal such as `new ('Ns\T')()` names its class exactly as written.
     */
    public function operand(Node $operand): ?string
    {
        if ($operand instanceof Name) {
            return ResolvedName::className($operand);
        }

        if ($operand instanceof String_ && preg_match('/^\\\\?([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*)$/', $operand->value, $match) === 1
            && !\in_array(strtolower($match[1]), ['self', 'static', 'parent'], true)) {
            return $match[1];
        }

        return null;
    }
}
