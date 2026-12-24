<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Reach\Allowance;

/** Reserve before retaining results, constructing messages or appending path steps. */
final readonly class ReachOutput
{
    public const int DEFAULT_BYTES = 67_108_864;

    private Allowance $bytes;
    private ?Allowance $items;

    public function __construct(int $bytes = self::DEFAULT_BYTES, ?int $preview = null)
    {
        $this->bytes = new Allowance('output_bytes', $bytes);
        $this->items = $preview === null ? null : new Allowance('preview', $preview);
    }

    public static function preview(): self
    {
        return new self(preview: 50_000);
    }

    /** @param iterable<string> $fields All repeated identity, label, name and path components. */
    public function reserveResult(iterable $fields): void
    {
        $this->items?->charge(1);
        $this->bytes->charge(4096);
        foreach ($fields as $field) {
            $this->reserveText($field);
        }
    }

    public function reserveText(string $text): void
    {
        $this->bytes->charge(\strlen($text), 4);
    }

    /** @param string|null $kind The published kind, when it differs from the dependency's. */
    public function reserveHop(Dependency $edge, ?string $kind = null): void
    {
        $this->items?->charge(1);
        $this->bytes->charge(512);
        $this->reserveText($edge->sourceLogical()->toString());
        $this->reserveText($edge->targetLogical()->toString());
        $this->reserveText($kind ?? $edge->type->value);
        $this->reserveText($edge->source->file->value());
    }
}
