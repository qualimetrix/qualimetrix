<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\DatabaseSection;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageDatabase;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\LinkedWorkspace;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\Measurements\ValueLookup;
use Throwable;
use Traversable;

/** Every cursor retains this session until iteration finishes. */
final readonly class ImageSession implements ImageSessionInterface
{
    private ImageDatabase $database;

    private function __construct(private ImageWorkspace|LinkedWorkspace $workspace, private string $terminal, private bool $ownsCopy)
    {
        $this->database = $workspace instanceof LinkedWorkspace
            ? $workspace->open()
            : ImageDatabase::open($workspace->path(), $workspace->ceiling);
    }

    public static function extracted(ImageWorkspace|LinkedWorkspace $workspace, string $terminal): self
    {
        return new self($workspace, $terminal, true);
    }

    public static function borrowed(ImageWorkspace $workspace, string $terminal): self
    {
        return new self($workspace, $terminal, false);
    }

    public function terminal(): string
    {
        return $this->terminal;
    }

    public function verify(): void
    {
        $this->database->verify();
    }

    public function checkpoint(int $bytes): void
    {
        $this->database->checkpoint($bytes);
    }

    public function records(string $section): iterable
    {
        return new DatabaseSection(function () use ($section): Traversable {
            $this->workspace->path();
            yield from $this->database->records($section);
        });
    }

    public function recordRange(string $section, int $first, int $count): iterable
    {
        return new DatabaseSection(function () use ($section, $first, $count): Traversable {
            $this->workspace->path();
            yield from $this->database->cursor($section, $first, $count);
        });
    }

    public function subjectByCanonical(string $canonical): iterable
    {
        return $this->subjects($canonical);
    }

    public function subjectById(int $id): iterable
    {
        return $this->subjects($id);
    }

    public function classSubjects(): iterable
    {
        return $this->subjects(null);
    }

    /** @return iterable<array{int,string,string,?int,string}> */
    private function subjects(int|string|null $key): iterable
    {
        return new DatabaseSection(function () use ($key): Traversable {
            $this->workspace->path();
            yield from $this->database->subjects($key);
        });
    }

    public function measurements(string $relation): iterable
    {
        return new DatabaseSection(function () use ($relation): Traversable {
            $this->workspace->path();
            yield from $this->database->measurements($relation);
        });
    }

    public function valuesForSubject(int $subject): iterable
    {
        return $this->values(ValueLookup::Subject, $subject);
    }

    public function valuesForDefinition(int $definition): iterable
    {
        return $this->values(ValueLookup::Definition, $definition);
    }

    /** @return iterable<array{int,int,int,int|float|null,?string,int}> */
    private function values(ValueLookup $lookup, int $id): iterable
    {
        return new DatabaseSection(function () use ($lookup, $id): Traversable {
            $this->workspace->path();
            yield from $this->database->values($lookup, $id);
        });
    }

    public function close(): void
    {
        $this->database->close();
    }

    public function release(): void
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Cleanup cannot replace the original read error.
            return;
        } finally {
            if ($this->ownsCopy) {
                $this->workspace->release();
            }
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
