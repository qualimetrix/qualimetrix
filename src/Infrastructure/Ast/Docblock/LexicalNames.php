<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor\NameResolver;

/** Replay lexical imports without resolving native nodes a second time. */
final class LexicalNames
{
    private NameResolver $imports;

    public function __construct()
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->imports = new NameResolver(new Collecting(), ['replaceNodes' => false]);
        $this->imports->beforeTraverse([]);
    }

    public function observe(Stmt $statement): void
    {
        if ($statement instanceof Stmt\Namespace_ || $statement instanceof Stmt\Use_ || $statement instanceof Stmt\GroupUse) {
            $this->imports->enterNode($statement);
        }
    }

    public function resolve(string $name): ?string
    {
        $class = self::className($name);

        return $class === null ? null : $this->imports->getNameContext()->getResolvedClassName($class)->toString();
    }

    private static function className(string $name): ?Name
    {
        $absolute = str_starts_with($name, '\\');
        $relative = str_starts_with(strtolower($name), 'namespace\\');
        $path = match (true) {
            $absolute => substr($name, 1),
            $relative => substr($name, 10),
            default => $name,
        };
        if (!self::validPath($path)) {
            return null;
        }

        return match (true) {
            $absolute => new Name\FullyQualified($path),
            $relative => new Name\Relative($path),
            default => new Name($path),
        };
    }

    private static function validPath(string $path): bool
    {
        foreach (explode('\\', $path) as $part) {
            if (preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $part) !== 1) {
                return false;
            }
        }

        return true;
    }
}
