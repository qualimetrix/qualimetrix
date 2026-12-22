<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\Observation;

use Qualimetrix\Infrastructure\Console\Invocation\CliSelectorDecoder;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Input\InputInterface;

/** Raw spellings only: ordinary preflight owns selector interpretation and diagnostics. */
final class ObservedOptions
{
    /** @var array{paths: list<string>, namespaces: list<string>} */
    public private(set) array $suppressions = ['paths' => [], 'namespaces' => []];

    private function __construct(public readonly bool $report, private int $entries, private int $bytes) {}

    public static function capture(InputInterface $input, int $entries, int $bytes): ?self
    {
        $options = new self((CommandLineSpelling::option($input, 'report') ?? '') !== '', $entries, $bytes);
        if ($options->report) {
            return $options;
        }

        return $options->retain($input, 'suppress-path', 'paths') && $options->retain($input, 'suppress-namespace', 'namespaces')
            ? $options : null;
    }

    public function hasLiteralNamespace(): bool
    {
        $decoder = new CliSelectorDecoder();
        foreach ($this->suppressions['namespaces'] as $value) {
            if ($decoder->isLiteralNamespace($value, '--suppress-namespace')) {
                return true;
            }
        }

        return false;
    }

    /** @param 'paths'|'namespaces' $key */
    private function retain(InputInterface $input, string $option, string $key): bool
    {
        $values = $input->hasOption($option) ? $input->getOption($option) : null;
        if ($values === null) {
            return true;
        }
        foreach (\is_array($values) ? $values : [$values] as $value) {
            if ($this->entries < 1) {
                return false;
            }
            $text = CommandLineSpelling::of($value, '--' . $option);
            if (\strlen($text) > $this->bytes) {
                return false;
            }
            --$this->entries;
            $this->bytes -= \strlen($text);
            $this->suppressions[$key][] = $text;
        }

        return true;
    }
}
