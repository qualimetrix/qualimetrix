<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\CurrentSnapshot;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ProjectFilesInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure;
use RuntimeException;

/** History owns its signals. Export provides the signal reader of its output claim. */
final readonly class SnapshotRuntime
{
    /**
     * @param Closure(Closure): void $protectInputs
     * @param Closure(): void $requireSQLite
     * @param Closure(): ?int $signal
     * @param (Closure(Closure(): void): void)|null $beginCleanup
     */
    public function __construct(
        public ProjectFilesInterface $files,
        public Closure $protectInputs,
        private Closure $requireSQLite,
        public Closure $signal,
        public ?Closure $beginCleanup = null,
    ) {}

    public function requireStorage(string ...$ids): void
    {
        foreach ($ids as $id) {
            if (!CurrentSnapshot::validId($id)) {
                throw ConfigurationRefusal::aboutCommandLineInput('id', 'Invalid snapshot ID. Expected a full snapshot ID.');
            }
        }
        try {
            ($this->requireSQLite)();
        } catch (RuntimeException $failure) {
            throw new SnapshotFailure($failure->getMessage(), previous: $failure);
        }
    }

    /**
     * @template T
     *
     * @param Closure(): T $read
     *
     * @return T
     */
    public static function read(Closure $read): mixed
    {
        try {
            return $read();
        } catch (SnapshotReadFailure $failure) {
            throw new SnapshotFailure($failure->getMessage());
        }
    }
}
