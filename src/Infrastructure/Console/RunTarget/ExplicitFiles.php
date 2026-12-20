<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use Symfony\Component\Console\Input\InputInterface;

/** Best-effort observation before configuration or discovery can reject the command. */
final class ExplicitFiles
{
    private const array OPTIONS = [
        'output' => ['--output', '-o'],
        'config' => ['--config', '-c'],
        'baseline' => ['--baseline'],
        'log-file' => ['--log-file'],
        'profile' => ['--profile'],
        'preset' => ['--preset'],
    ];

    public static function afterBindingFailure(InputInterface $input, Closure $protect): void
    {
        foreach (self::OPTIONS as $name => $spellings) {
            $value = $input->hasOption($name) ? $input->getOption($name) : null;
            // A partial bind preserves grouped options and the last parsed value.
            if ($value === null || $value === false || $value === []) {
                self::option($name, $input->getParameterOption($spellings, null, true), $protect);
            }
        }
        self::bound($input, $protect);
    }

    public static function bound(InputInterface $input, Closure $protect): void
    {
        foreach (array_keys(self::OPTIONS) as $name) {
            if ($input->hasOption($name)) {
                self::option($name, $input->getOption($name), $protect);
            }
        }
        foreach (['baseline', 'map', 'paths'] as $name) {
            if (!$input->hasArgument($name)) {
                continue;
            }
            $value = $input->getArgument($name);
            foreach (\is_array($value) ? $value : [$value] as $path) {
                $protect(TargetAccess::observe($path)?->physical());
            }
        }
    }

    private static function option(string $option, mixed $values, Closure $protect): void
    {
        if ($option !== 'preset') {
            $protect(TargetAccess::observe($values)?->physical());
            return;
        }
        foreach (\is_array($values) ? $values : [$values] as $value) {
            if (!\is_string($value)) {
                continue;
            }
            foreach (explode(',', $value) as $part) {
                $name = trim($part);
                if (self::isPath($name)) {
                    $protect(TargetAccess::observe($name)?->physical());
                }
            }
        }
    }

    private static function isPath(string $name): bool
    {
        return str_contains($name, '/') || str_contains($name, '\\') || str_ends_with($name, '.yaml') || str_ends_with($name, '.yml');
    }
}
