<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use RuntimeException;

/**
 * One additional binding, from graph admission through the last explanation.
 *
 * @qmx-threshold coupling.cbo 22 -- Restoration and graph verification charge the same assignment budget as capture before allocating layer facts.
 */
final class AssignmentWork
{
    private int $ceiling = \PHP_INT_MAX;
    private int $allocationLimit = \PHP_INT_MAX;

    public function __construct(private int $entries, private int $bytes)
    {
        if ($entries < 1 || $bytes < 1) {
            throw new AssignmentLimit();
        }
    }

    /** After record consumption, only the reconstructed graph needs a new context index. */
    public static function forGraphVerification(int $entries, int $bytes): self
    {
        $work = new self($entries, $bytes);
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
    public function checkMemory(): void
    {
        if ($this->ceiling !== \PHP_INT_MAX && (memory_get_usage() >= $this->ceiling || memory_get_usage(true) > $this->allocationLimit)) {
            // A resource refusal must not authorize refreshing an otherwise valid snapshot.
            throw new RuntimeException('Insufficient memory for snapshot contexts. Check PHP memory_limit.');
        }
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

    public function reserve(int $count, int $repeat = 1): void
    {
        $this->checkMemory();
        self::charge($this->entries, $count, $repeat);
    }

    public function bytes(int $length, int $repeat = 1, int $copies = 1): void
    {
        self::charge($this->bytes, $length, $repeat, $copies);
    }

    private static function charge(int &$remaining, int $amount, int $repeat, int $copies = 1): void
    {
        if ($amount < 0 || $repeat < 0 || $copies < 1 || ($repeat > 0 && $amount > intdiv(intdiv($remaining, $copies), $repeat))) {
            throw new AssignmentLimit();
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
            $path = $this->admitClass($declaration->logical);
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

        return array_values($paths);
    }

    private function admitClass(LogicalClassPath $class): SymbolPath
    {
        $this->path($class->symbolPath);

        return $class->symbolPath;
    }

    public function path(SymbolPath $path): void
    {
        $this->reserve(2);
        $length = \strlen($path->namespace ?? '') + \strlen($path->type ?? '') + 1;
        // Joined FQN, trimmed spelling and folded identity.
        $this->bytes($length, 3);
        $this->classKey($length);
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

    public function context(string $name, int $cuts, int $ancestors, int $attributes): void
    {
        $this->reserve(2 + $cuts);
        $this->reserve($ancestors, 3);
        $this->reserve($attributes, 2);
        $this->bytes(\strlen($name), 2);
    }
}
