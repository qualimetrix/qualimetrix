<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Format;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotReadFailure;
use RuntimeException;
use UnexpectedValueException;

/** Drop the borrowed graph as soon as the stored answers have been admitted. */
final class StoredViews implements AssignmentRead
{
    private ?AssignmentRead $facts = null;

    /**
     * @param list<string> $names
     * @param Closure():AssignmentRead $load
     */
    public function __construct(private readonly ImageSessionInterface $session, private readonly array $names, private ?Closure $load) {}

    public function admit(): AssignmentRead
    {
        if ($this->facts !== null) {
            return $this->facts;
        }
        $load = $this->load ?? throw new SnapshotReadFailure('Snapshot view loading already failed.');
        $this->load = null;
        try {
            $facts = $load();
            if ($facts->viewNames() !== $this->names) {
                throw new UnexpectedValueException('Snapshot views contradict the summary.');
            }

            return $this->facts = $facts;
        } finally {
            if ($this->facts === null) {
                $this->session->release();
            }
        }
    }

    private function read(): AssignmentRead
    {
        try {
            return $this->admit();
        } catch (RuntimeException $error) {
            throw new SnapshotReadFailure('Cannot read snapshot views.', previous: $error);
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
            throw new SnapshotReadFailure('Cannot read snapshot assignments.', previous: $error);
        }
    }

    public function observedNames(): array
    {
        return $this->read()->observedNames();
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
        return $this->read()->definitions($viewName);
    }

    public function explain(string $observedName, string $viewName, int $layerIndex): array
    {
        return $this->read()->explain($observedName, $viewName, $layerIndex);
    }

    public function exposed(string $observedName, string $viewName, int $layerIndex): bool
    {
        return $this->read()->exposed($observedName, $viewName, $layerIndex);
    }
}
