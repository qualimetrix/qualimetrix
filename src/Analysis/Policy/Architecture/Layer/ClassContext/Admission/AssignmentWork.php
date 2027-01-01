<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Core\Symbol\SymbolPath;
use RuntimeException;

/**
 * One additional binding, from graph admission through the last explanation.
 *
 * @qmx-threshold coupling.cbo 26 -- Live placement, projected spelling indexes, direction replay and saved assignments share admission checks but own separate allowances.
 */
final class AssignmentWork
{
    private int $ceiling = \PHP_INT_MAX;
    private int $allocationLimit = \PHP_INT_MAX;
    private int $failureCode = 0;

    /** @param (Closure(int):void)|null $checkpoint */
    public function __construct(public private(set) int $entries, public private(set) int $bytes, public readonly ?Closure $checkpoint = null)
    {
        if (min($entries, $bytes) < 1) {
            throw new AssignmentLimit();
        }
    }

    /** Live placement and template replay each guard their own retained state across views. */
    public static function forPlacement(int $entries = 4_000_000, int $bytes = 134_217_728, int $failureCode = 0): self
    {
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        $ceiling = min(memory_get_usage() + 134_217_728, $limit > 0 ? $limit - 16_777_216 : \PHP_INT_MAX);

        $work = new self($entries, $bytes, static function (int $upcoming) use ($ceiling, $failureCode): void {
            if (memory_get_usage() + $upcoming >= $ceiling) {
                throw new AssignmentLimit('Placement memory limit reached.', code: $failureCode);
            }
        });
        $work->failureCode = $failureCode;
        return $work;
    }

    /**
     * Standalone verification falls back to a local guard when no session checkpoint is supplied.
     *
     * @param (Closure(int):void)|null $checkpoint
     */
    public static function forGraphVerification(int $entries, int $bytes, ?Closure $checkpoint = null): self
    {
        $work = new self($entries, $bytes, $checkpoint);
        if ($checkpoint !== null) {
            $checkpoint(0);

            return $work;
        }
        $limit = ini_parse_quantity((string) \ini_get('memory_limit'));
        // The released decoder leaves reusable pages in the PHP allocator.
        $start = memory_get_usage();
        $available = $limit > 0 ? $limit - $start : \PHP_INT_MAX;
        $work->ceiling = $start + min(536_870_912, $available - max(8_388_608, intdiv($available, 4)));
        $work->allocationLimit = $limit > 0 ? $limit - 8_388_608 : \PHP_INT_MAX;
        $work->checkMemory();

        return $work;
    }

    /** A single context can retain a complete ancestor chain. Check during construction. */
    public function checkMemory(int $upcoming = 0): void
    {
        $this->checkpoint?->__invoke($upcoming);
        if ($this->ceiling !== \PHP_INT_MAX && (memory_get_usage() >= $this->ceiling || memory_get_usage(true) > $this->allocationLimit)) {
            // A resource refusal must not authorize refreshing an otherwise valid snapshot.
            throw new RuntimeException('Insufficient memory for snapshot contexts. Check PHP memory_limit.');
        }
    }

    /** A doubled table may coexist with the original: 16 bytes per packed value, 40 per indexed bucket. */
    public static function growth(int $size, int $width = 40): int
    {
        return $size >= 8 && ($size & ($size - 1)) === 0 ? 2 * $width * $size + 64 : 0;
    }

    public function growing(int $size): void
    {
        $this->checkpoint?->__invoke(self::growth($size));
    }

    public function appending(int $size): void
    {
        $this->checkpoint?->__invoke(self::growth($size, 16));
    }

    /** @param list<mixed> $row */
    public function record(array $row): void
    {
        $this->reserve(1);
        foreach ($row as $value) {
            if (\is_string($value)) {
                $this->bytes(\strlen($value));
            }
        }
    }

    public function reserve(int $count, int $repeat = 1, int $upcoming = 0): void
    {
        $this->checkMemory($upcoming);
        $this->charge($this->entries, $count, $repeat, 1, 'Assignment work units exhausted.');
    }

    public function bytes(int $length, int $repeat = 1, int $copies = 1): void
    {
        $this->charge($this->bytes, $length, $repeat, $copies, 'Assignment byte budget exhausted.');
    }

    private function charge(int &$remaining, int $amount, int $repeat, int $copies, string $reason): void
    {
        if (min($amount, $repeat) < 0 || $copies < 1 || ($repeat > 0 && $amount > intdiv(intdiv($remaining, $copies), $repeat))) {
            throw new AssignmentLimit($reason, code: $this->failureCode);
        }
        $remaining -= $amount * $repeat * $copies;
    }

    /** @return list<SymbolPath> */
    public function universe(DependencyFactsInterface $graph): array
    {
        $declarations = $graph->getClassLikeDeclarations();
        $this->reserve(\count($declarations), 5);
        $paths = [];
        foreach ($declarations as $declaration) {
            $path = $declaration->logical->symbolPath;
            $this->path($path);
            $this->growing(\count($paths));
            $paths[$path->toCanonical()] = $path;
        }
        foreach ($graph->getOrdinaryClasses() as $class) {
            $this->path($class);
        }
        foreach ([$graph->getAllDependencies(), $graph->getDeclarationDependencies()] as $edges) {
            $this->reserve(\count($edges), 2);
            foreach ($edges as $edge) {
                $this->path($edge->sourceLogical());
                $this->path($edge->targetLogical());
            }
        }

        $this->checkMemory(32 * \count($paths));

        return array_values($paths);
    }

    public function path(SymbolPath $path): void
    {
        $this->reserve(2);
        $length = \strlen((string) $path->namespace) + \strlen((string) $path->type) + 1;
        // Joined FQN, trimmed spelling and folded identity.
        $this->bytes($length, 3);
        $this->classKey($length);
    }

    /** Pattern bytes and fixed compiler overhead, also charged when replaying stored rows. */
    public function compilation(int $length, int $repetitions): void
    {
        $this->bytes(32, $repetitions);
        $this->bytes($length, $repetitions, 12);
    }

    public function observedKey(string $name): void
    {
        $length = \strlen($name);
        $this->bytes($length, 2); // Leading trim and split components.
        $this->classKey($length);
    }

    private function classKey(int $length): void
    {
        // Percent replacement and invalid-byte rewrite each expand original bytes at most threefold.
        $this->bytes($length, 2, 3);
        // Namespace prefix, qualified name and class key each include at most one separator.
        $this->bytes($length, 3, 3);
        $this->bytes(3 + 6);
    }

    public function prefixes(string $name): void
    {
        $length = \strlen($name);
        $this->bytes($length);
        $segments = 1 + substr_count($name, '\\');
        $this->reserve($segments, 4);
        // Reserve every spelling, folded key and canonical winner before splitting.
        $this->bytes($length, $segments * 3);
    }

    public function external(ExternalSupertypes $facts): void
    {
        $this->reserve(2);
        $this->bytes(\strlen($facts->declaredSpelling ?? '') + \strlen($facts->parent ?? ''));
        foreach ([$facts->traits, $facts->interfaces] as $relations) {
            $this->reserve(\count($relations));
            foreach ($relations as $name) {
                $this->bytes(\strlen($name));
            }
        }
    }

    public function context(string $name, int $cuts, int $ancestors, int $attributes, int $cached = 0): void
    {
        $this->reserve(2 + $cuts);
        $this->reserve($ancestors, 3);
        $this->reserve($attributes, 2);
        $this->bytes(\strlen($name), 2);
        // Four lookup sets, plus packed copies for cuts and the Stringable walk.
        $this->checkMemory(144 * ($ancestors + $cuts) + 80 * $attributes + self::growth($cached));
    }
}
