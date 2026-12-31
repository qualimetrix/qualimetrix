<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Configuration\Document\Merge;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;

/** Present during per-layer validation only. The fold consumes the instruction. */
final readonly class EntryRemoval implements ResolvedValueInterface
{
    /** @param list<string> $path */
    public function __construct(public array $path, public Provenance $writer, public string $notice) {}

    public function plain(): false
    {
        return false;
    }

    public function contributors(): array
    {
        return [$this->writer];
    }

    public function refuse(string $summary): never
    {
        throw Provenance::refusalOf([$this->writer], $summary);
    }
}
