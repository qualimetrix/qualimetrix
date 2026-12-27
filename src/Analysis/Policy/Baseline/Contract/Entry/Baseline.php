<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Baseline\Contract\Entry;

use DateTimeImmutable;

use InvalidArgumentException;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RecordedExclusions;
use Qualimetrix\Analysis\Policy\Baseline\Contract\RunScope;

use Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineFormatVersion;
use Qualimetrix\Analysis\Policy\Baseline\DocumentReading\BaselineLoader;
use Qualimetrix\Analysis\Policy\Baseline\DocumentWriting\BaselineWriter;

/**
 * A loaded or freshly captured baseline file: when it was written, over which paths, under which exclusions, and the entries it holds.
 *
 * The version is not a field of this type; {@see BaselineFormatVersion} owns
 * it, because it names a fact about the *format*, not about a loaded
 * snapshot. This type *is* the current format's shape; a file carrying any
 * other version never becomes an instance of it, because {@see BaselineLoader}
 * refuses to build one. A `version` field here would invite code that reads
 * it and branches, which is the shim the project's compatibility policy rules
 * out.
 *
 * Valid and inert entries are kept apart (see {@see InertBaselineEntry}).
 * Everything that suppresses reads {@see $entries}; everything that reports
 * problems reads {@see $inertEntries}; nothing has to remember to filter.
 */
final readonly class Baseline
{
    /** @var array<string, BaselineEntry> identity key => entry */
    private array $byIdentityKey;

    /** @var array<string, InertBaselineEntry> */
    private array $inertByIdentityKey;

    /**
     * The analysed path set that produced this file, in the normal form of
     * {@see RunScope::normalize()} — the normalisation is an invariant of
     * the *file*, so it is enforced here rather than by whichever component
     * happens to build the object.
     *
     * @var list<string>
     */
    public array $scope;

    /**
     * @param list<string> $scope the analysed path set; normalized on the way in, so capture,
     *                            load and any future `update` all produce one normal form
     * @param list<BaselineEntry> $entries
     * @param list<InertBaselineEntry> $inertEntries
     * @param ?string $sourceContentHash the compare-and-swap token of the file this was
     *                                   loaded from — see {@see BaselineWriter}. It describes
     *                                   *this object's provenance*, not the file's content:
     *                                   nothing in the file is a hash
     * @param bool $expectsSourceAbsence whether the source snapshot was absent. It is distinct
     *                                   from no provenance: a writer must refuse if the target
     *                                   appeared before it acquired its lock.
     *
     * @throws InvalidArgumentException when two entries claim one identity. The loader
     *                                  turns such entries inert before constructing, so
     *                                  reaching this means an in-memory programming error
     */
    public function __construct(
        public DateTimeImmutable $generated,
        array $scope,
        public array $entries,
        public RecordedExclusions $exclusions,
        public array $inertEntries = [],
        public ?string $sourceContentHash = null,
        public bool $expectsSourceAbsence = false,
    ) {
        if ($sourceContentHash !== null && $expectsSourceAbsence) {
            throw new InvalidArgumentException(
                'Baseline source provenance cannot expect both content and absence.',
            );
        }

        $this->scope = RunScope::normalize($scope);

        $byIdentityKey = [];

        foreach ($entries as $entry) {
            $key = $entry->identity->key();

            if (isset($byIdentityKey[$key])) {
                throw new InvalidArgumentException(\sprintf(
                    'Two baseline entries claim the identity %s.',
                    $entry->identity->describe(),
                ));
            }

            $byIdentityKey[$key] = $entry;
        }

        $this->byIdentityKey = $byIdentityKey;
        $this->inertByIdentityKey = self::indexInert($inertEntries);
    }

    /**
     * Number of applicable entries. Inert ones are counted separately —
     * reporting "42 entries" and then suppressing on 40 of them would be a
     * lie in the direction that matters.
     */
    public function count(): int
    {
        return \count($this->entries);
    }

    /**
     * Every entry the file holds, applicable or not.
     *
     * What a command reporting "the file now has N entries" must use:
     * {@see count()} answers "how many of them suppress", which is a different
     * question and a misleading answer to this one.
     */
    public function totalCount(): int
    {
        return \count($this->entries) + \count($this->inertEntries);
    }

    public function findByIdentity(BaselineIdentity $identity): ?BaselineEntry
    {
        return $this->byIdentityKey[$identity->key()] ?? null;
    }

    /**
     * The inert line claiming this identity, when the loader could read the
     * identity but not apply the entry. Prefer the first reason in vocabulary order.
     */
    public function findInertByIdentity(BaselineIdentity $identity): ?InertBaselineEntry
    {
        return $this->inertByIdentityKey[$identity->key()] ?? null;
    }

    /**
     * @param list<InertBaselineEntry> $entries
     *
     * @return array<string, InertBaselineEntry>
     */
    private static function indexInert(array $entries): array
    {
        $priority = array_flip(array_column(InertEntryReason::cases(), 'value'));
        $index = [];
        foreach ($entries as $entry) {
            $key = $entry->identity?->key();
            if ($key !== null && (!isset($index[$key]) || $priority[$entry->reason->value] < $priority[$index[$key]->reason->value])) {
                $index[$key] = $entry;
            }
        }

        return $index;
    }

    public function hasIdentity(BaselineIdentity $identity): bool
    {
        return isset($this->byIdentityKey[$identity->key()]);
    }

    /**
     * Entries whose identity did not appear in the run.
     *
     * Keyed on the complete identity (subject, channel, occurrence and edge), not on the symbol: under the
     * finer identity a repaired finding strands its own entry and leaves its
     * neighbours under the same symbol untouched, which is the whole point
     * of the change. What the caller does with the answer differs by
     * caller — staleness reports it, `--show-stale` counts it — but the
     * predicate is one predicate.
     *
     * @param list<string> $measuredIdentityKeys {@see BaselineIdentity::key()} of every
     *                                           identity the run measured
     *
     * @return list<BaselineEntry>
     */
    public function staleEntries(array $measuredIdentityKeys): array
    {
        $measured = array_flip($measuredIdentityKeys);
        $stale = [];

        foreach ($this->entries as $entry) {
            if (!isset($measured[$entry->identity->key()])) {
                $stale[] = $entry;
            }
        }

        return $stale;
    }

    /**
     * The distinct subject keys the file mentions, valid and inert alike.
     *
     * @return list<string>
     */
    public function subjectKeys(): array
    {
        $keys = [];

        foreach ($this->entries as $entry) {
            $keys[$entry->identity->subjectKey] = true;
        }

        foreach ($this->inertEntries as $inert) {
            $keys[$inert->subjectKey] = true;
        }

        return array_keys($keys);
    }

    /**
     * The same baseline with its source provenance dropped.
     *
     * Needed when a baseline is written somewhere other than where it came
     * from: neither "the target still holds what I read" nor "the target was
     * absent" says anything about a different file.
     */
    public function detached(): self
    {
        return new self(
            generated: $this->generated,
            scope: $this->scope,
            entries: $this->entries,
            exclusions: $this->exclusions,
            inertEntries: $this->inertEntries,
            sourceContentHash: null,
            expectsSourceAbsence: false,
        );
    }

    /**
     * The same baseline holding the compare-and-swap token of a write that
     * has just landed.
     *
     * The counterpart of {@see detached()}: {@see BaselineWriter::write()}
     * returns the token for the bytes it wrote, and without a way to put it
     * back a caller that writes the same instance twice — a read-modify-write
     * such as `update` — would be refused by its own first write.
     */
    public function withSourceContentHash(string $sourceContentHash): self
    {
        return new self(
            generated: $this->generated,
            scope: $this->scope,
            entries: $this->entries,
            exclusions: $this->exclusions,
            inertEntries: $this->inertEntries,
            sourceContentHash: $sourceContentHash,
            expectsSourceAbsence: false,
        );
    }

    /**
     * The same baseline expecting its target to remain absent until the
     * write's compare-and-swap check. This is provenance too: `generate`
     * may create a path that was absent at its snapshot, but must
     * not erase a file another process created while it was measuring.
     */
    public function withExpectedSourceAbsence(): self
    {
        return new self(
            generated: $this->generated,
            scope: $this->scope,
            entries: $this->entries,
            exclusions: $this->exclusions,
            inertEntries: $this->inertEntries,
            sourceContentHash: null,
            expectsSourceAbsence: true,
        );
    }
}
