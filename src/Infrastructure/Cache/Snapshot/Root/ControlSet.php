<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Qualimetrix\Core\FileTarget\TemporarySibling;

/** Expected names for one phase. Only the elected creator may observe a partial set. */
final readonly class ControlSet
{
    private const array PAIR = ['catalog', 'writers'];
    private const array COMPLETE = ['catalog', 'state', 'writers'];

    private function __construct(
        public RootDirectory $directory,
        public ControlFile $writers,
        public ControlFile $catalog,
        private ?ControlFile $marker,
    ) {}

    public static function pair(RootDirectory $directory): self
    {
        self::expect($directory, self::PAIR);

        return new self($directory, ControlFile::inspect($directory, 'writers'), ControlFile::inspect($directory, 'catalog'), null);
    }

    public static function complete(RootDirectory $directory): self
    {
        self::expect($directory, self::COMPLETE);

        return new self(
            $directory,
            ControlFile::inspect($directory, 'writers'),
            ControlFile::inspect($directory, 'catalog'),
            ControlFile::inspect($directory, 'state'),
        );
    }

    public static function acquire(RootDirectory $directory, ControlAccess $access, float $deadline, BarrierMode $mode): self
    {
        if ($directory->identity === null) {
            throw new RootFailure(RootRefusal::Absent);
        }
        $files = self::complete($directory);
        $access->acquire($files->writers, $files->catalog, $deadline, $mode);

        return $files;
    }

    /** @param list<string> $expected */
    public static function expect(RootDirectory $directory, array $expected): void
    {
        $entries = $directory->entries();
        if ($entries !== $expected) {
            foreach ($entries as $entry) {
                if (!\in_array($entry, self::COMPLETE, true) && !TemporarySibling::ownsName($entry)) {
                    throw new RootFailure(RootRefusal::Unsafe);
                }
            }
            throw new RootFailure(RootRefusal::Incomplete);
        }
    }

    /** @param list<string> $expected */
    public static function expectStage(RootDirectory $directory, array $expected): void
    {
        $entries = $directory->entries();
        $temporary = array_values(array_diff($entries, $expected));
        if (\count($temporary) !== 1 || !TemporarySibling::ownsName($temporary[0]) || array_diff($expected, $entries) !== []) {
            throw new RootFailure(RootRefusal::Unsafe);
        }
    }

    public function verifyPair(ControlAccess $access): void
    {
        self::expect($this->directory, self::PAIR);
        $access->verify($this->writers, $this->catalog);
    }

    public function verifyStagedState(ControlAccess $access): void
    {
        self::expectStage($this->directory, self::PAIR);
        $access->verify($this->writers, $this->catalog);
    }

    public function activeState(ControlAccess $access): RootState
    {
        $access->verify($this->writers, $this->catalog);
        self::expect($this->directory, self::COMPLETE);
        $state = $this->marker?->readState() ?? throw new RootFailure(RootRefusal::Incomplete);
        $access->verify($this->writers, $this->catalog);
        $this->marker->verify();
        $this->directory->checkIdentity();
        if ($state->directory !== $this->directory->identity?->inode
            || $state->writers !== $this->writers->identity->inode
            || $state->catalog !== $this->catalog->identity->inode) {
            throw new RootFailure(RootRefusal::Invalid);
        }
        if ($state->frozen) {
            throw new RootFailure(RootRefusal::Frozen);
        }

        return $state;
    }
}
