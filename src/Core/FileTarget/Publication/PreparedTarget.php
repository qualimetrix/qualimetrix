<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget\Publication;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\TemporarySibling;

/** A private sibling held until one complete document can be published. */
final class PreparedTarget
{
    private readonly FileReplacement $replacement;

    private function __construct(
        private readonly ResolvedTarget $target,
        private readonly TemporarySibling $temporary,
    ) {
        $this->replacement = new FileReplacement($temporary);
    }

    private function __clone() {}

    public static function prepare(ResolvedTarget $target): self
    {
        (new ReplacementDestination($target))->assertPrepared();

        return new self($target, FileReplacement::prepareTemporary($target));
    }

    public function target(): ResolvedTarget
    {
        return $this->target;
    }

    public function siblingPath(): string
    {
        return $this->temporary->path()->value();
    }

    public function siblingIdentity(): FileIdentity
    {
        return $this->replacement->siblingIdentity();
    }

    /** @param ?callable(): void $beforePublish */
    public function publish(string $bytes, ?int $mode, NewName $newName, ?callable $beforePublish = null): void
    {
        $this->publishChunks([$bytes], $mode, $newName, $beforePublish);
    }

    /**
     * @param iterable<string> $chunks
     * @param ?callable(): void $beforePublish
     */
    public function publishChunks(iterable $chunks, ?int $mode, NewName $newName, ?callable $beforePublish = null): void
    {
        $this->replacement->publishChunks($this->target, $chunks, $mode, $newName, $beforePublish);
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
