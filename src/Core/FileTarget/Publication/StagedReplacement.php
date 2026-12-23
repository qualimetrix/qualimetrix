<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget\Publication;

use Closure;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;

/** A private document whose final name is chosen after its writer closes. */
final class StagedReplacement
{
    private readonly FileReplacement $replacement;

    private function __construct(private readonly TemporarySibling $temporary)
    {
        $this->replacement = new FileReplacement($temporary);
    }

    private function __clone() {}

    public static function create(AbsolutePath $directory): self
    {
        ReplacementDestination::assertPhysicalDirectory($directory);

        return new self(TemporarySibling::create($directory));
    }

    /** @param iterable<string> $chunks */
    public function append(iterable $chunks): void
    {
        $this->replacement->append($chunks);
    }

    /** @param iterable<string> $chunks */
    public function seal(iterable $chunks): void
    {
        $this->replacement->seal($chunks);
    }

    /** @param Closure(): void $checkCancellation */
    public function publishNew(ResolvedTarget $target, Closure $checkCancellation): void
    {
        $this->replacement->publishNew($target, $checkCancellation);
    }

    /** @return 'pending'|'attempting'|'committed' */
    public function publicationState(): string
    {
        return $this->replacement->publicationState();
    }

    public function discard(): void
    {
        $this->temporary->discard();
    }
}
