<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure;
use RuntimeException;
use UnexpectedValueException;

/**
 * Drop the borrowed graph as soon as the stored answers have been admitted.
 *
 * @phpstan-type Observer Closure(array{viewName:string,observedName:string,edgeEndOnly:bool,...<string,mixed>}):void
 */
final class StoredViews implements AssignmentRead
{
    private ?AssignmentRead $facts = null;

    /**
     * @param list<string> $names
     * @param Closure(Observer|null):AssignmentRead $load
     * @param Closure():list<string> $observed
     */
    public function __construct(
        private readonly ImageSessionInterface $session,
        private readonly array $names,
        private ?Closure $load,
        private ?Closure $observed,
    ) {}

    /** @param Observer|null $observe Only called on first admission. */
    public function admit(?Closure $observe = null): AssignmentRead
    {
        if ($this->facts !== null) {
            return $this->facts;
        }
        $load = $this->load ?? throw new SnapshotReadFailure('Snapshot view loading already failed.');
        $this->load = null;
        try {
            $facts = $load($observe);
            if ($facts->viewNames() !== $this->names) {
                throw new UnexpectedValueException('Snapshot views contradict the summary.');
            }

            // Only admitted answers can replace the name source of the verified graph.
            $this->observed = null;

            return $this->facts = $facts;
        } finally {
            if ($this->facts === null) {
                $this->session->release();
            }
        }
    }

    /**
     * Returns false when admission already ran and the caller needs a fresh cursor.
     *
     * @param Observer $observe
     */
    public function observeAdmission(Closure $observe): bool
    {
        if ($this->facts !== null) {
            return false;
        }
        $this->read($observe);

        return true;
    }

    /** @param Observer|null $observe */
    private function read(?Closure $observe = null): AssignmentRead
    {
        try {
            return $this->admit($observe);
        } catch (RuntimeException $error) {
            throw SnapshotReadFailure::during('views', $error);
        }
    }

    public function assignments(): iterable
    {
        $facts = $this->read();

        return self::rows($facts);
    }

    /** @return iterable<array{viewName:string,observedName:string,edgeEndOnly:bool,...<string,mixed>}> */
    private static function rows(AssignmentRead $facts): iterable
    {
        try {
            yield from $facts->assignments();
        } catch (RuntimeException $error) {
            throw SnapshotReadFailure::during('assignments', $error);
        }
    }

    public function observedNames(): array
    {
        if ($this->facts !== null) {
            return $this->facts->observedNames();
        }
        $observed = $this->observed ?? throw new SnapshotReadFailure('Snapshot graph name loading already failed.');
        $this->observed = null;
        try {
            $names = $observed();
            $this->observed = static fn() => $names;

            return $names;
        } catch (RuntimeException $error) {
            throw SnapshotReadFailure::during('graph names', $error);
        }
    }

    public function viewNames(): array
    {
        return $this->read()->viewNames();
    }

    public function entryCriteria(): array
    {
        return $this->read()->entryCriteria();
    }

    public function entryOutcomes(): array
    {
        return $this->read()->entryOutcomes();
    }

    public function maxReachWork(): int
    {
        return $this->read()->maxReachWork();
    }

    public function metadata(string $viewName): array
    {
        return $this->read()->metadata($viewName);
    }

    public function context(string $observedName): ?array
    {
        return $this->read()->context($observedName);
    }

    public function policy(string $viewName): array
    {
        return $this->read()->policy($viewName);
    }

    public function definitions(string $viewName): array
    {
        try {
            return $this->read()->definitions($viewName);
        } catch (RuntimeException $error) {
            throw SnapshotReadFailure::during('layer definitions', $error);
        }
    }

    public function explain(string $observedName, string $viewName, int $layerIndex): array
    {
        try {
            return $this->read()->explain($observedName, $viewName, $layerIndex);
        } catch (UnexpectedValueException $error) {
            throw SnapshotReadFailure::during('layer explanation', $error);
        }
    }

    public function exposed(string $observedName, string $viewName, int $layerIndex): bool
    {
        try {
            return $this->read()->exposed($observedName, $viewName, $layerIndex);
        } catch (UnexpectedValueException $error) {
            throw SnapshotReadFailure::during('layer exposure', $error);
        }
    }
}
