<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

/**
 * Prior method uncertainty that can still affect a live placement answer.
 *
 * @phpstan-import-type Projection from DeclarationRelations
 */
final class MethodContributors
{
    /** @var array<string, int> Exact context key to its position in the accepted cache. */
    private array $positions = [];
    /** @var array<string, bool> Whether a skipped endpoint has enough evidence, not its method status. */
    private array $proofs = [];

    /** @param Projection $projection */
    public function __construct(private readonly DeclarationRelations $relations, private readonly array $projection)
    {
        $work = $relations->work;
        $contexts = $projection['observed'][0];
        $work?->reserve(\count($contexts));
        $position = 0;
        foreach ($contexts as $key => $context) {
            ++$position;
            if (!$context->implicitStringableKnown) {
                $work?->bytes(\strlen($key));
                $work?->growing(\count($this->positions));
                $this->positions[$key] = $position;
            }
        }
    }

    /**
     * @param non-empty-list<string> $visited
     * @param array<string, bool|null> $statuses
     */
    public function resolved(string $key, array $visited, array $statuses): bool
    {
        if (!isset($this->positions[$key])) {
            return true;
        }
        if ($this->projection['doubts'] === null) {
            return false;
        }
        $work = $this->relations->work;
        $work?->reserve(\count($visited), upcoming: 2048 + 80 * \count($visited));
        $current = [];
        foreach ($visited as $name) {
            $work?->bytes(\strlen($name));
            $current[$name] = true;
        }
        foreach ($this->contributors($key) as $name) {
            if (isset($current[$name]) && !$this->settled($name, $statuses)) {
                return false;
            }
        }

        return true;
    }

    /** @return iterable<string> Apply the cutoff to the original spelling, then normalize for the intersection. */
    private function contributors(string $key): iterable
    {
        $previous = $this->projection['observed'][0][$key];
        $first = $this->projection['doubts'];
        $work = $this->relations->work;
        foreach ([[$previous->fqn], $previous->parentClasses, $previous->interfaces] as $names) {
            $work?->reserve(\count($names));
            foreach ($names as $old) {
                $work?->bytes(\strlen($old));
                if (isset($first[$old]) && $first[$old] <= $this->positions[$key]) {
                    yield $this->relations->headers->installedTarget($old);
                }
            }
        }
    }

    /** @param array<string, bool|null> $statuses */
    private function settled(string $name, array $statuses): bool
    {
        if (\array_key_exists($name, $statuses)) {
            return $statuses[$name] !== null;
        }
        if (!isset($this->proofs[$name])) {
            $this->relations->work?->growing(\count($this->proofs));
            $this->proofs[$name] = $this->materialized($name, $statuses);
        }

        return $this->proofs[$name];
    }

    /**
     * The subject's method can stop inference before ancestry loads this endpoint.
     * Only inspect the resulting direct facts; never apply it or load a source.
     *
     * @param array<string, bool|null> $statuses
     */
    private function materialized(string $name, array $statuses): bool
    {
        if ($this->relations->headers->builtinStringability($name) !== null) {
            return true;
        }
        $installed = $this->relations->installed;
        if (!$installed->known($name)) {
            return false;
        }
        $answer = $installed->answers[$name];
        if ($answer->declaresToString) {
            return true;
        }
        $unknown = $answer->aliasesTraitMethodAsToString;
        foreach (InstalledFacts::targets($answer) as $source) {
            $status = $this->sourceStatus($source, $statuses);
            if ($status === true) {
                return true;
            }
            $unknown = $unknown || $status === null;
        }

        return !$unknown;
    }

    /** @param array<string, bool|null> $statuses */
    private function sourceStatus(string $name, array $statuses): ?bool
    {
        $this->relations->work?->reserve(1);
        $this->relations->work?->bytes(\strlen($name));

        $status = $statuses[$name] ?? $this->relations->headers->builtinStringability($name);
        if ($status !== null) {
            return $status;
        }

        return $this->relations->installed->terminalMethod($name);
    }
}
