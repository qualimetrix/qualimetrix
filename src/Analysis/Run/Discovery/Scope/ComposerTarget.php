<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Discovery\Scope;

use InvalidArgumentException;
use Qualimetrix\Analysis\Run\Configuration\ProjectScopePaths;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\PathFactory;
use ValueError;

/** Resolve a captured autoload location without listing it or widening discovery. */
final class ComposerTarget
{
    public static function written(AbsolutePath $root, string $target): AbsolutePath
    {
        return PathFactory::fromCliArgument($target, $root);
    }

    public static function supportedFile(string $kind, string $target, string $physical): bool
    {
        return is_file($physical) && str_ends_with($target, '.php') && str_ends_with($physical, '.php') && !str_starts_with($kind, 'psr-');
    }

    /** @return array{AbsolutePath, string|false} */
    public static function resolve(AbsolutePath $root, string $target): array
    {
        $path = self::written($root, $target);
        [$physical] = NativeCall::attempt(static fn() => realpath($path->value()));

        return [$path, $physical];
    }

    /** False is a confirmed absence. An unresolved link or glob is never an absent literal. */
    public static function physical(AbsolutePath $root, string $target): string|false|null
    {
        if (strpbrk($target, "*?[]\\\0") !== false || \in_array('..', explode('/', $target), true)) {
            return null;
        }
        try {
            [$path, $resolved] = self::resolve($root, $target);
            if ($resolved !== false) {
                return $resolved;
            }
            while (!is_dir($path->value())) {
                if (is_link($path->value()) || !ProjectScopePaths::confirmedMissing($path)) {
                    return null;
                }
                $parent = \dirname($path->value());
                if ($parent === $path->value()) {
                    return null;
                }
                $path = AbsolutePath::fromString($parent);
            }

            return false;
        } catch (InvalidArgumentException|ValueError) {
            return null;
        }
    }
}
