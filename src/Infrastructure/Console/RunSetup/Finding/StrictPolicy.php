<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\Finding;

use LogicException;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;

final class StrictPolicy
{
    private const array ALLOWED = [
        'strict-policy', 'config', 'working-dir', 'help', 'silent', 'quiet', 'version', 'ansi', 'no-interaction', 'verbose',
        'format', 'output', 'fail-on', 'no-cache', 'cache-dir', 'snapshot', 'no-snapshot', 'clear-cache', 'baseline',
        'show-stale', 'show-suppressed', 'workers', 'memory-limit', 'log-file', 'log-level', 'no-progress', 'profile',
        'profile-format', 'group-by', 'format-opt', 'detail', 'top', 'all',
    ];
    private const array REFUSED = [
        'preset', 'exclude', 'suppress-path', 'suppress-namespace', 'include-generated', 'include-autoload-dev',
        'namespace', 'class', 'no-suppression-annotations', 'report', 'report-strict', 'exclude-health',
        'disable-rule', 'only-rule', 'rule-opt',
    ];

    /** @param list<string> $aliases */
    public static function conflict(InputInterface $input, InputDefinition $definition, array $aliases): ?string
    {
        $arguments = array_diff(array_keys($definition->getArguments()), ['command', 'paths']);
        if ($arguments !== []) {
            throw new LogicException('Unclassified strict policy arguments: ' . implode(', ', $arguments));
        }
        $options = array_keys($definition->getOptions());
        $refused = [...self::REFUSED, ...$aliases];
        $unknown = array_diff($options, self::ALLOWED, $refused);
        if ($unknown !== []) {
            throw new LogicException('Unclassified strict policy options: ' . implode(', ', $unknown));
        }
        if ($input->getArgument('paths') !== []) {
            return 'Cannot combine --strict-policy with positional paths.';
        }
        $authored = self::authored($input, $definition);
        foreach (array_intersect($refused, $authored) as $name) {
            return "Cannot combine --strict-policy with --$name.";
        }
        return null;
    }

    /** @return list<string> */
    private static function authored(InputInterface $input, InputDefinition $definition): array
    {
        // Ask Symfony to bind without adding defaults, including on versions without getRawOptions().
        $bound = clone $input;
        $bound->bind(new class ([...$definition->getArguments(), ...$definition->getOptions()]) extends InputDefinition {
            /** @return array{} */
            public function getOptionDefaults(): array
            {
                return [];
            }
        });
        return array_keys($bound->getOptions());
    }
}
