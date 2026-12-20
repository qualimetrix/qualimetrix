<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Ast\Docblock;

use PhpParser\ErrorHandler\Collecting;
use PhpParser\NameContext;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/** Replay lexical imports without resolving native nodes a second time. */
final class LexicalNames
{
    private NameContext $imports;

    /** @var array<string, true> */
    private array $aliases = [];

    public function __construct()
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->aliases = [];
        $this->imports = new NameContext(new Collecting());
        $this->imports->startNamespace();
    }

    public function observe(Stmt $statement): void
    {
        if ($statement instanceof Stmt\Namespace_) {
            $this->aliases = [];
            $this->imports->startNamespace($statement->name);
        } elseif ($statement instanceof Stmt\Use_ || $statement instanceof Stmt\GroupUse) {
            $prefix = $statement instanceof Stmt\GroupUse ? $statement->prefix . '\\' : '';
            foreach ($statement->uses as $item) {
                if (($statement->type | $item->type) === Stmt\Use_::TYPE_NORMAL) {
                    $alias = (string) $item->getAlias();
                    $this->aliases[strtolower($alias)] = true;
                    $this->imports->addAlias(new Name($prefix . $item->name), $alias, Stmt\Use_::TYPE_NORMAL);
                }
            }
        }
    }

    public function hasClassImport(string $name): bool
    {
        return isset($this->aliases[strtolower($name)]);
    }

    public function resolve(string $name): ?string
    {
        $class = self::className($name);

        return $class === null ? null : $this->imports->getResolvedClassName($class)->toString();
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
