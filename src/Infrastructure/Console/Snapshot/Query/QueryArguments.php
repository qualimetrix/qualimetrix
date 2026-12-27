<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Query;

use InvalidArgumentException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyRelationTokens;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\ReachQuestion;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;

final class QueryArguments
{
    /** @return array<string,mixed> */
    public static function read(InputInterface $input, InputDefinition $definition, string $operation, ?string $id): array
    {
        if ($id !== null) {
            self::fixed($input, $definition);
        }
        $arguments = self::subjects($input, $definition);
        $view = CommandLineSpelling::option($input, 'view');
        $group = CommandLineSpelling::option($input, 'group-by');
        $kind = CommandLineSpelling::option($input, 'kind');
        $level = CommandLineSpelling::option($input, 'level') ?? 'class';
        self::validate($operation, $arguments, $view, $group, $kind, $level);
        $arguments += self::proposal($input, $level);

        $arguments += [
            'class' => null, 'view' => $view, 'groupBy' => $group, 'kind' => $kind, 'level' => $level,
            'depth' => self::positive($input, 'depth'), 'maxPaths' => self::positive($input, 'max-paths'),
            'by' => CommandLineSpelling::option($input, 'by') ?? 'entry-point',
            'transitive' => $input->hasOption('transitive') && $input->getOption('transitive') === true,
            'maxReachWork' => CommandLineSpelling::option($input, 'max-reach-work') === null ? null : self::positive($input, 'max-reach-work'),
        ];
        if ($operation === 'consumers' || $operation === 'unreached') {
            ReachQuestion::validate($arguments);
        }

        return $arguments;
    }

    /** @return array{proposeCut?:string} */
    private static function proposal(InputInterface $input, string $level): array
    {
        $member = CommandLineSpelling::option($input, 'propose-cut');
        if ($member === null) {
            return [];
        }
        if ($level === 'class' || trim($member) === '') {
            throw ConfigurationRefusal::aboutCommandLineInput('--propose-cut', 'Use --propose-cut=GROUP with --level=view:NAME or --level=namespace:N.');
        }

        return ['proposeCut' => $member];
    }

    /** @return array<string,string> */
    private static function subjects(InputInterface $input, InputDefinition $definition): array
    {
        $arguments = [];
        foreach (['class', 'from', 'to'] as $name) {
            $value = $definition->hasArgument($name) && $definition->getArgument($name)->isRequired()
                ? CommandLineSpelling::requiredArgument($input, $name)
                : CommandLineSpelling::argument($input, $name) ?? CommandLineSpelling::option($input, $name);
            if ($value !== null) {
                $arguments[$name] = self::name($value);
            }
        }

        return $arguments;
    }

    private static function fixed(InputInterface $input, InputDefinition $definition): void
    {
        foreach (['config', 'preset', 'workers', 'verify', 'no-cache', 'no-refresh'] as $option) {
            if ($input->getOption($option) !== $definition->getOption($option)->getDefault()) {
                throw new InvalidArgumentException('Cannot combine --snapshot with --' . $option . '.');
            }
        }
        if (CommandLineSpelling::arguments($input, 'paths') !== [] || CommandLineSpelling::options($input, 'path') !== []) {
            throw new InvalidArgumentException('Cannot combine --snapshot with live paths.');
        }
    }

    /** @param array<string,string> $arguments */
    private static function validate(string $operation, array $arguments, ?string $view, ?string $group, ?string $kind, string $level): void
    {
        if ($kind !== null && DependencyRelationTokens::expand($kind) === null) {
            throw new InvalidArgumentException('Unknown dependency kind. Expected ' . implode(', ', DependencyRelationTokens::acceptedTokens()) . '.');
        }
        if ($view === '' || ($operation === 'explain' && $view === null)) {
            throw new InvalidArgumentException('Expected a non-empty --view.');
        }
        if ($operation === 'edges') {
            self::edges($arguments, $view, $group);
        }
        self::selector($group);
        self::selector($level === 'class' ? null : $level);
    }

    private static function selector(?string $selector): void
    {
        if ($selector !== null && preg_match('/\A(?:view:.+|namespace:[1-9][0-9]{0,8})\z/', $selector) !== 1) {
            throw new InvalidArgumentException('Expected view:<name> or namespace:<depth>.');
        }
    }

    /** @param array<string,string> $arguments */
    private static function edges(array $arguments, ?string $view, ?string $group): void
    {
        if (isset($arguments['from']) !== isset($arguments['to'])) {
            throw new InvalidArgumentException('Name both --from and --to, or neither for the group matrix.');
        }
        if (($view === null) === ($group === null) || ($group !== null && !str_starts_with($group, 'namespace:'))) {
            throw new InvalidArgumentException('Choose --view or --group-by=namespace:<depth>.');
        }
    }

    private static function name(string $value): string
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException('A class or group name cannot be empty.');
        }

        return $value;
    }

    private static function positive(InputInterface $input, string $name): int
    {
        $value = CommandLineSpelling::option($input, $name) ?? '1';
        if ((string) (int) $value !== $value || (int) $value < 1) {
            throw new InvalidArgumentException('Expected a positive integer for --' . $name . '.');
        }

        return (int) $value;
    }
}
