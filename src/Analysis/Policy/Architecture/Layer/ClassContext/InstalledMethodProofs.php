<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

/**
 * A skipped contributor can depend on traits that were read only in the accepted run.
 * A positive proof needs one witness path; a negative proof needs every branch.
 *
 * @phpstan-type Proof array{status: bool, depth: int}
 */
final class InstalledMethodProofs
{
    /** @var array<string, Proof|null> Null means no proof even with the full depth allowance. */
    private array $proofs = [];
    private bool $depthLimited = false;

    public function __construct(private readonly DeclarationRelations $relations, private readonly int $depth) {}

    /** @param array<string, bool|null> $statuses */
    public function status(string $name, array $statuses): ?bool
    {
        $seen = [];
        $this->depthLimited = false;
        $proof = $this->visit($name, $this->depth, $statuses, $seen);
        if ($proof !== null) {
            return $proof['status'];
        }
        // Only an exhaustive miss rules out a witness from every open branch.
        // Otherwise a later search starting closer to the leaf may still succeed.
        $open = $this->depthLimited ? [$name => true] : $seen;
        $this->relations->work?->reserve(\count($open));
        foreach ($open as $source => $_) {
            $this->relations->work?->growing(\count($this->proofs));
            $this->proofs[$source] ??= null;
        }

        return null;
    }

    /**
     * @param array<string, bool|null> $statuses
     * @param array<string, int> $seen Largest remaining depth in this search.
     *
     * @return Proof|null
     */
    private function visit(string $name, int $remaining, array $statuses, array &$seen): ?array
    {
        $work = $this->relations->work;
        \assert($work !== null);
        $work->reserve(1, upcoming: 2048 + \strlen($name));
        $work->bytes(\strlen($name));
        $headers = $this->relations->headers;
        $builtin = $headers->builtinStringability($name);
        if ($builtin !== null || $headers->project($name)) {
            $status = $builtin ?? $statuses[$name] ?? null;

            return $status === null ? null : ['status' => $status, 'depth' => 0];
        }
        if (\array_key_exists($name, $this->proofs)) {
            $proof = $this->proofs[$name];
            if ($proof === null || $proof['depth'] <= $remaining) {
                return $proof;
            }
            $this->depthLimited = true;
        }

        return $this->search($name, $remaining, $statuses, $seen);
    }

    /**
     * @param array<string, bool|null> $statuses
     * @param array<string, int> $seen
     *
     * @return Proof|null
     */
    private function search(string $name, int $remaining, array $statuses, array &$seen): ?array
    {
        // A back edge always has less depth. An inconclusive diamond only needs
        // another visit when a shorter path gives it more room.
        if ($remaining === 0) {
            $this->depthLimited = true;
            return null;
        }
        if (($seen[$name] ?? 0) >= $remaining) {
            return null;
        }
        $work = $this->relations->work;
        \assert($work !== null);
        $work->growing(\count($seen));
        $seen[$name] = $remaining;
        $answer = $this->relations->installed->observed($name);
        if (!isset($answer->declaredSpelling)) {
            return null;
        }
        $proof = $answer->declaresToString
            ? ['status' => true, 'depth' => 1]
            : $this->sources(InstalledFacts::targets($answer), $answer->aliasesTraitMethodAsToString ? null : 1, $remaining, $statuses, $seen);
        if ($proof !== null) {
            $work->growing(\count($this->proofs));
            $this->proofs[$name] = $proof;
        }

        return $proof;
    }

    /**
     * @param iterable<string> $sources
     * @param int|null $negativeDepth Null if an alias or incomplete branch prevents a negative proof.
     * @param array<string, bool|null> $statuses
     * @param array<string, int> $seen
     *
     * @return Proof|null
     */
    private function sources(iterable $sources, ?int $negativeDepth, int $remaining, array $statuses, array &$seen): ?array
    {
        foreach ($sources as $source) {
            $this->relations->work?->reserve(1, upcoming: 4096);
            $child = $this->visit($source, $remaining - 1, $statuses, $seen);
            if ($child === null) {
                $negativeDepth = null;
            } elseif ($child['status']) {
                return ['status' => true, 'depth' => 1 + $child['depth']];
            } elseif ($negativeDepth !== null) {
                $negativeDepth = max($negativeDepth, 1 + $child['depth']);
            }
        }

        return $negativeDepth === null ? null : ['status' => false, 'depth' => $negativeDepth];
    }
}
