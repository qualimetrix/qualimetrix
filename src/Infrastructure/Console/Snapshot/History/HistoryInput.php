<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\History;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;

final class HistoryInput
{
    public static function requiredId(InputInterface $input): string
    {
        return CommandLineSpelling::requiredArgument($input, 'id');
    }

    public static function showId(InputInterface $input, InputDefinition $definition): ?string
    {
        $id = CommandLineSpelling::argument($input, 'id');
        if ($id === null) {
            return null;
        }
        foreach (['verify', 'no-refresh', 'config', 'preset', 'workers', 'no-cache'] as $name) {
            if ($input->getOption($name) !== $definition->getOption($name)->getDefault()) {
                throw ConfigurationRefusal::aboutCommandLineInput('--' . $name, 'A fixed snapshot cannot use live analysis options.');
            }
        }
        if (trim($id) === '') {
            throw ConfigurationRefusal::aboutCommandLineInput('id', 'Expected a full snapshot ID.');
        }

        return $id;
    }

    public static function pin(InputInterface $input): ?string
    {
        $pin = CommandLineSpelling::option($input, 'pin');
        if ($pin !== null && preg_match('/\A[^\x00-\x1f\x7f]{1,128}\z/u', $pin) !== 1) {
            throw ConfigurationRefusal::aboutCommandLineInput('--pin', 'Expected 1 to 128 UTF-8 characters without control characters for --pin.');
        }

        return $pin;
    }

    public static function directory(InputInterface $input): ?string
    {
        return CommandLineSpelling::option($input, 'cache-dir');
    }

    public static function validate(InputInterface $input): int
    {
        if (!\in_array(CommandLineSpelling::option($input, 'format'), ['text', 'json'], true)) {
            throw ConfigurationRefusal::aboutCommandLineInput('--format', 'Expected --format=text or --format=json.');
        }
        $cache = self::directory($input);
        if ($cache !== null && (trim($cache) === '' || str_contains($cache, "\0"))) {
            throw ConfigurationRefusal::aboutCommandLineInput('--cache-dir', 'Expected a non-empty cache directory.');
        }
        $limit = CommandLineSpelling::option($input, 'limit') ?? '';
        if ((string) (int) $limit !== $limit || (int) $limit < 1) {
            throw ConfigurationRefusal::aboutCommandLineInput('--limit', 'Expected a positive integer for --limit.');
        }

        return (int) $limit;
    }
}
