<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup\Observation;

use Qualimetrix\Infrastructure\Console\Invocation\CliSelectorDecoder;
use Qualimetrix\Infrastructure\Console\Invocation\CommandLineSpelling;
use Symfony\Component\Console\Input\InputInterface;

/** Ordered spellings and the remaining allowance for direct preflight. */
final class ObservedOptions
{
    // Split (1), quoted, subtree and framed bodies (2 each), display and diagnostic (3).
    // Fixed space covers separators, PCRE framing, warning and refusal wording.
    private const int DECODE_COPIES = 10;
    private const int DECODE_OVERHEAD = 512;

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

    /**
     * Strict comparison with the retained lists also rejects non-list keys.
     *
     * @param array<mixed> $paths
     * @param array<mixed> $namespaces
     */
    public function confirms(array $paths, array $namespaces, ?string $firstLiteral): bool
    {
        return $paths === $this->suppressions['paths'] && $namespaces === $this->suppressions['namespaces']
            && ($firstLiteral === null || \in_array($firstLiteral, $namespaces, true));
    }

    public function hasLiteralNamespace(): ?bool
    {
        $decoder = new CliSelectorDecoder();
        foreach ($this->suppressions['namespaces'] as $value) {
            $length = \strlen($value);
            if ($this->entries < 1 || $this->bytes < self::DECODE_OVERHEAD
                || $length > intdiv($this->bytes - self::DECODE_OVERHEAD, self::DECODE_COPIES)
            ) {
                return null;
            }
            --$this->entries;
            $this->bytes -= self::DECODE_OVERHEAD + self::DECODE_COPIES * $length;
            if (CliSelectorDecoder::isLiteralNamespace($decoder->decodeNamespace($value, '--suppress-namespace'))) {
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
