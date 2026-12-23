<?php

declare(strict_types=1);

namespace Qualimetrix\Core\FileTarget\Publication;

use Closure;
use LogicException;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Core\FileTarget\Resolution\ResolvedTarget;
use Qualimetrix\Core\FileTarget\SiblingIdentity;
use Qualimetrix\Core\FileTarget\TargetKind;
use Qualimetrix\Core\FileTarget\TemporarySibling;
use Qualimetrix\Core\Path\AbsolutePath;

final class FileReplacement
{
    /** @var 'pending'|'attempting'|'committed' */
    private string $state = 'pending';

    private int $size = 0;

    /** @var 'fresh'|'open'|'writing'|'sealed'|'closed' */
    private string $stage = 'fresh';

    /** @internal */
    public function __construct(private readonly TemporarySibling $temporary)
    {
        $temporary->trackReplacement();
    }

    private function __clone() {}

    public static function replace(ResolvedTarget $target, string $bytes, ?int $mode, NewName $newName): void
    {
        $temporary = self::prepareTemporary($target);
        try {
            self::publishPrepared($target, $temporary, $bytes, $mode, $newName);
        } finally {
            $temporary->discard();
        }
    }

    /** @internal */
    public static function prepareTemporary(ResolvedTarget $target): TemporarySibling
    {
        if ($target->kind !== TargetKind::Regular && $target->kind !== TargetKind::Absent) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $target->spelling, 'replacement requires a regular file or absent name');
        }
        $path = $target->path?->value() ?? throw new LogicException('Replacement path is missing');
        try {
            return TemporarySibling::create(AbsolutePath::fromString(\dirname($path)));
        } catch (FileTargetFailure $failure) {
            throw new FileTargetFailure(
                $failure->kind,
                $target->spelling,
                $failure->reason,
                $failure->spelling . ($failure->detail === '' ? '' : ': ' . $failure->detail),
            );
        }
    }

    /** @param ?callable(): void $beforePublish */
    public static function publishPrepared(
        ResolvedTarget $target,
        TemporarySibling $temporary,
        string $bytes,
        ?int $mode,
        NewName $newName,
        ?callable $beforePublish = null,
    ): void {
        (new self($temporary))->publishChunks($target, [$bytes], $mode, $newName, $beforePublish);
    }

    /** @return 'pending'|'attempting'|'committed' */
    public function publicationState(): string
    {
        return $this->state;
    }

    /** @internal */
    public function siblingIdentity(): FileIdentity
    {
        $path = $this->temporary->path()->value();
        $this->temporary->assertOwner($path);
        $identity = SiblingIdentity::heldIdentity($this->temporary->handle());
        if (\is_string($identity)) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $path, 'cannot inspect held replacement', $identity);
        }

        return $identity;
    }

    /**
     * @internal
     *
     * @param iterable<string> $chunks
     * @param ?callable(): void $beforePublish
     */
    public function publishChunks(
        ResolvedTarget $target,
        iterable $chunks,
        ?int $mode,
        NewName $newName,
        ?callable $beforePublish,
    ): void {
        $this->temporary->reserve($target->spelling);
        $this->write($chunks, $target->spelling);
        $destination = new ReplacementDestination($target);
        $path = $destination->validate($this->temporary);
        $permissions = $mode ?? $destination->defaultMode($path);
        $this->setMode($target->spelling, $permissions);
        if ($beforePublish !== null) {
            $beforePublish();
        }
        $destination->validate($this->temporary);
        if ($mode === null && $permissions !== $destination->defaultMode($path)) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $target->spelling, 'target mode changed before replacement');
        }
        $this->commit($target, $path, $permissions, $newName, null);
    }

    /**
     * @internal
     *
     * @param iterable<string> $chunks
     */
    public function append(iterable $chunks): void
    {
        $this->writeStage($chunks);
        $this->finishStageWrite('open');
    }

    /**
     * @internal
     *
     * @param iterable<string> $chunks
     */
    public function seal(iterable $chunks): void
    {
        $path = $this->temporary->path()->value();
        $this->writeStage($chunks);
        $this->setMode($path, 0600);
        $this->temporary->sealForReading();
        $this->temporary->verifyName($path, $this->size, 0600, $path);
        $this->finishStageWrite('sealed');
    }

    /**
     * @internal
     *
     * @param Closure(): void $checkCancellation
     */
    public function publishNew(ResolvedTarget $target, Closure $checkCancellation): void
    {
        $this->temporary->assertOwner($target->spelling);
        $previous = $this->stage;
        $this->stage = 'closed';
        if ($previous !== 'sealed') {
            throw new LogicException('A sealed, unpublished document is required');
        }
        if ($target->kind !== TargetKind::Absent || $target->spelling !== $target->path?->value()) {
            throw new FileTargetFailure(FileTargetFailureKind::IdentityChanged, $target->spelling, 'staged publication requires a literal absent name');
        }
        $path = (new ReplacementDestination($target))->validate($this->temporary);
        $this->commit($target, $path, 0600, NewName::Exclusive, $checkCancellation);
    }

    /** @param iterable<string> $chunks */
    private function writeStage(iterable $chunks): void
    {
        $path = $this->temporary->path()->value();
        $this->temporary->assertOwner($path);
        $previous = $this->stage;
        $this->stage = 'writing';
        if ($previous === 'fresh') {
            $this->temporary->reserve($path);
        } elseif ($previous !== 'open') {
            $this->stage = 'closed';
            throw new LogicException('The staged document is no longer writable');
        }

        $this->write($chunks, $path);
    }

    /** @param 'open'|'sealed' $next */
    private function finishStageWrite(string $next): void
    {
        // A producer can catch the exception from a recursive call.
        if ($this->stage !== 'writing') {
            throw new LogicException('Recursive staged write');
        }
        $this->stage = $next;
    }

    /** @param iterable<string> $chunks */
    private function write(iterable $chunks, string $spelling): void
    {
        $this->size = CheckedWrite::transfer($this->temporary->handle(), $chunks, $spelling, $this->size);
    }

    private function setMode(string $spelling, int $mode): void
    {
        $path = $this->temporary->path()->value();
        $this->temporary->verifyName($path, $this->size, null, $spelling);
        [$changed, $warning] = NativeCall::attempt(static fn() => chmod($path, $mode));
        if (!$changed) {
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $spelling, 'cannot set replacement mode', $warning ?? 'unknown error');
        }
        $this->temporary->verifyName($path, $this->size, $mode, $spelling);
    }

    /** @param ?Closure(): void $checkCancellation */
    private function commit(ResolvedTarget $target, string $path, int $mode, NewName $newName, ?Closure $checkCancellation): void
    {
        $source = $this->temporary->path()->value();
        $exclusive = $target->kind === TargetKind::Absent && $newName === NewName::Exclusive;
        $this->temporary->verifyName($source, $this->size, $mode, $target->spelling);
        $checkCancellation?->__invoke();
        $this->temporary->assertOwner($target->spelling);
        [$published, $warning] = NativeCall::attempt(function () use ($exclusive, $source, $path): bool {
            $this->state = 'attempting';
            $success = $exclusive ? link($source, $path) : rename($source, $path);
            if ($success && !$exclusive) {
                $this->temporary->consumeName();
            }
            $this->state = $success ? 'committed' : 'pending';

            return $success;
        });
        if (!$published) {
            if ($exclusive) {
                self::exclusiveLinkFailure($target, $path, $warning);
            }
            throw new FileTargetFailure(FileTargetFailureKind::Unopenable, $target->spelling, 'cannot publish replacement', $warning ?? 'unknown error');
        }
        $this->temporary->verifyName($path, $this->size, $mode, $target->spelling);
    }

    private static function exclusiveLinkFailure(ResolvedTarget $target, string $path, ?string $warning): never
    {
        clearstatcache(true, $path);
        [$appeared] = NativeCall::attempt(static fn() => lstat($path));
        if ($appeared !== false) {
            throw new FileTargetFailure(FileTargetFailureKind::Appeared, $target->spelling, 'target appeared before exclusive replacement');
        }

        throw new FileTargetFailure(FileTargetFailureKind::NoHardLinks, $target->spelling, 'filesystem cannot create a hard link', $warning ?? 'unknown error');
    }
}
