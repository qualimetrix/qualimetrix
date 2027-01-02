<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageEnvelope;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageWriteFailure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\PendingImageInterface;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseFailure;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageDatabase;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\WorkspaceCleanup;
use Throwable;

final class PendingImage implements PendingImageInterface
{
    private ?ImageDatabase $writer;
    private ?ImageEnvelope $validated = null;

    /** @param (Closure(Closure(): void): (Closure(): void))|null $registerExhaustion */
    public static function begin(ProjectDirectory $directory, string $root, ?Closure $registerExhaustion): self
    {
        $target = $workspace = null;
        try {
            WorkspaceCleanup::protect(static function () use (&$target, $directory): void {
                $target = new PendingFile($directory, StagedReplacement::create($directory->path));
            });
            \assert($target instanceof PendingFile);
            $workspace = ImageWorkspace::create($root, $registerExhaustion);

            return new self($target, $workspace);
        } catch (Throwable $failure) {
            $workspace?->release();
            try {
                $target?->discard();
            } catch (Throwable) {
                throw $failure;
            }
            throw $failure;
        }
    }

    private function __construct(private readonly PendingFile $target, private readonly ImageWorkspace $workspace)
    {
        $this->writer = ImageDatabase::create($workspace->path());
    }

    public function checkpoint(int $bytes): void
    {
        try {
            ($this->writer ?? throw new LogicException('Snapshot writer already closed.'))->checkpoint($bytes);
        } catch (DatabaseFailure $failure) {
            throw new ImageWriteFailure($failure->getMessage(), previous: $failure);
        }
    }

    public function append(string $section, iterable $records): void
    {
        try {
            ($this->writer ?? throw new LogicException('Snapshot writer already closed.'))->append($section, $records);
        } catch (DatabaseFailure $failure) {
            throw new ImageWriteFailure($failure->getMessage(), previous: $failure);
        }
    }

    public function appendMeasurements(string $relation, iterable $rows): void
    {
        try {
            ($this->writer ?? throw new LogicException('Snapshot writer already closed.'))->appendMeasurements($relation, $rows);
        } catch (DatabaseFailure $failure) {
            throw new ImageWriteFailure($failure->getMessage(), previous: $failure);
        }
    }

    public function seal(string $suffix, Closure $terminal, Closure $validate, Closure $cancel): ImageEnvelope
    {
        $database = $this->writer ?? throw new LogicException('Snapshot writer already closed.');
        $cancel();
        $database->seal();
        $this->writer = null;
        $length = $this->workspace->startValidation();
        $receipt = ImageEnvelope::seal($suffix, $length, $this->workspace->chunks(), $terminal);
        $session = ImageSession::borrowed($this->workspace, $receipt->terminal);
        try {
            $cancel();
            $session->verify();
            $validate($session);
        } catch (Throwable $failure) {
            $session->release();
            throw $failure;
        }
        $session->close();
        $cancel();

        return $this->validated = $receipt;
    }

    public function publish(ImageEnvelope $receipt, Closure $cancel): void
    {
        if ($this->validated !== $receipt) {
            throw new LogicException('Expected the unused validation receipt for this candidate.');
        }
        $this->validated = null;
        $cancel();
        $this->target->publish($receipt->publish($this->workspace->chunks()), $receipt->suffix, $cancel);
    }

    public function publicationState(): string
    {
        return $this->target->publicationState();
    }

    public function discard(): void
    {
        $this->validated = null;
        $writer = $this->writer;
        $this->writer = null;
        try {
            $writer?->close();
        } finally {
            try {
                $this->workspace->close();
            } finally {
                $this->target->discard();
            }
        }
    }
}
