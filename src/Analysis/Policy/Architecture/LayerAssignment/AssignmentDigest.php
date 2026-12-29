<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerAssignment;

use HashContext;
use Qualimetrix\Core\Symbol\SymbolPath;
use UnexpectedValueException;

/** One pass over ordered, flat owner tuples, before any storage encoding. */
final class AssignmentDigest
{
    private readonly HashContext $hash;
    private int $count = 0;
    private ?string $sealed = null;

    public function __construct()
    {
        $this->hash = hash_init('sha256');
    }

    /** @param list<mixed> $record */
    public function record(array $record): void
    {
        foreach ($record as $value) {
            if ($value !== null && !\is_string($value) && !\is_int($value) && !\is_bool($value)) {
                throw new UnexpectedValueException('Invalid assignment field.');
            }
        }
        // Scalar list serialization frames types, lengths and arbitrary string bytes.
        hash_update($this->hash, serialize($record));
        ++$this->count;
    }

    /** @param array{bool,bool,list<SymbolPath>|list<string>|null} $schedule */
    public function seal(array $schedule): string
    {
        [$prepared, $queried, $paths] = $schedule;
        $this->record(['schedule', $prepared, $queried, $paths !== null]);
        foreach ($paths ?? [] as $path) {
            $this->record(['question', $path instanceof SymbolPath ? $path->toCanonical() : $path]);
        }
        $this->record(['count', $this->count]);

        return $this->sealed = hash_final($this->hash, true);
    }

    public function matches(string $candidate): bool
    {
        return $this->sealed === $candidate;
    }
}
