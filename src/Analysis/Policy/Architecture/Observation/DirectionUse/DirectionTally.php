<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Observation\DirectionUse;

use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Direction admission is independent of visibility, cycle marks and other producers. */
final class DirectionTally
{
    /** @var array<string, array<string, DirectionWitness>> */
    private array $outgoing = [];
    /** @var array<string, true> Layers with a verified project declaration. */
    private array $internal = [];

    /** @param list<DirectionWitness> $questions */
    public function __construct(
        private readonly DirectionOwners $owners,
        private readonly DirectionPopulation $population,
        private readonly array $questions,
    ) {
        foreach ($questions as $question) {
            $use = $question->selection;
            $this->outgoing[$use->from][$use->to] = $question;
            $question->uncertainty = $this->owners->scope->problem($use);
            $question->stale = $this->owners->missing($use->to);
        }
    }

    /**
     * A disputed endpoint affects only compatible questions. Leave them
     * open for later edges, even when the disputed edge was the first one.
     *
     * @return iterable<DirectionWitness>
     */
    public function eligible(SymbolPath $source, SymbolPath $target, string $kind): iterable
    {
        $work = $this->population->work;
        $work->reserve(1);
        $from = $this->owners->possible($source);
        $to = $this->owners->possible($target);
        $work->reserve($from === null ? \count($this->outgoing) : \count($from));
        foreach ($from ?? $this->outgoing as $name => $_) {
            $targets = $this->outgoing[$name] ?? [];
            $work->reserve(\count($targets));
            foreach ($targets as $question) {
                if (!$question->allows($kind, $to)) {
                    continue;
                }
                if (!self::certain($from, $to)) {
                    $question->uncertainty ??= 'An eligible dependency has uncertain layer ownership.';
                    continue;
                }
                yield $question;
            }
        }
    }

    /**
     * @param array<string,true>|null $from
     * @param array<string,true>|null $to
     */
    private static function certain(?array $from, ?array $to): bool
    {
        return $from !== null && $to !== null && \count($from) === 1 && \count($to) === 1;
    }

    /** After all edges, further declarations can only add to the set of proven layers. */
    public function finish(?string $failure): ?string
    {
        if ($failure === null) {
            try {
                $this->collectLayers();
            } catch (AssignmentLimit $limit) {
                $failure = $limit->getMessage() === '' ? 'Insufficient resources to confirm direction use.' : $limit->getMessage();
            }
        }
        foreach ($this->questions as $question) {
            $use = $question->selection;
            if (!$question->used && !isset($this->internal[$use->from], $this->internal[$use->to])) {
                $question->uncertainty ??= $failure ?? 'Both layers need a verified internal declaration to establish absence.';
            }
        }
        return $failure;
    }

    /** A layer hit by a package name alone cannot establish an internal population. */
    private function collectLayers(): void
    {
        foreach ($this->population->declared as $path) {
            $this->population->work->reserve(1);
            $possible = $this->owners->possible($path);
            if ($possible !== null && \count($possible) === 1) {
                $this->internal[array_key_first($possible)] = true;
            }
        }
    }
}
