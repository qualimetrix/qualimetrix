<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use InvalidArgumentException;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Input\ArgvInput;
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
        'path' => ['--path'],
    ];

    public static function afterBindingFailure(InputInterface $input, Closure $protect): void
    {
        foreach (self::OPTIONS as $name => $spellings) {
            $value = $input->hasOption($name) ? $input->getOption($name) : null;
            // A partial bind preserves grouped options and the last parsed value.
            if ($name === 'preset' || $name === 'path' || $value === null || $value === false || $value === []) {
                foreach (self::unbound($input, $spellings) as $raw) {
                    self::option($name, $raw, $protect);
                }
            }
        }
        self::bound($input, $protect);
    }

    /** @return iterable<string|null> */
    public static function snapshotDirectories(InputInterface $input): iterable
    {
        // Symfony may have stopped binding before the cache override.
        $found = false;
        // ArrayInput can bind options after a numeric separator that raw option lookup ignores.
        // Until dispatch succeeds neither the project nor the scope of a clear is certain.
        if (!$input instanceof ArgvInput && $input->hasParameterOption('--')) {
            throw new InvalidArgumentException('Cannot determine snapshot scope across an embedded separator.');
        }
        $bound = CommandLineSpelling::option($input, 'cache-dir');
        foreach (self::unbound($input, ['--cache-dir']) as $value) {
            $directory = CommandLineSpelling::of($value, '--cache-dir');
            if (trim($directory) === '' || str_contains($directory, "\0")) {
                throw new InvalidArgumentException('Expected a non-empty cache directory.');
            }
            yield $directory;
            $found = true;
            if ($directory === $bound) {
                $bound = null;
            }
        }
        if (!$found || $bound !== null) {
            yield $bound;
        }
    }

    /**
     * Symfony returns only the first raw occurrence. Ask it about each
     * possible option and its operand, stopping before positional-only input.
     *
     * @param list<string> $spellings
     *
     * @return iterable<mixed>
     */
    private static function unbound(InputInterface $input, array $spellings): iterable
    {
        if (!$input instanceof ArgvInput) {
            if ($input->hasParameterOption($spellings, true)) {
                yield $input->getParameterOption($spellings, null, true);
            }
            return;
        }
        $tokens = $input->getRawTokens();
        foreach ($tokens as $index => $token) {
            if ($token === '--') {
                break;
            }
            if (!str_starts_with($token, '-')) {
                continue;
            }
            $next = $tokens[$index + 1] ?? '--';
            // A following option is a separate probe, never this option's operand.
            $probe = new ArgvInput(str_starts_with($next, '-') ? ['', $token] : ['', $token, $next]);
            if ($probe->hasParameterOption($spellings, true)) {
                yield $probe->getParameterOption($spellings, null, true);
            }
        }
    }

    public static function bound(InputInterface $input, Closure $protect): void
    {
        foreach (array_keys(self::OPTIONS) as $name) {
            if ($input->hasOption($name)) {
                self::option($name, $input->getOption($name), $protect);
            }
        }
        foreach (['baseline', 'map', 'paths', 'files'] as $name) {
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
        foreach (\is_array($values) ? $values : [$values] as $value) {
            if ($option !== 'preset') {
                $protect(TargetAccess::observe($value)?->physical());
                continue;
            }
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
