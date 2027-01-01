<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext;

/**
 * Keep placement consistent with the ordinary answer at its observation time.
 * An independent alias already seen then must still count, even if a method now
 * stops inference earlier. A later alias cannot change that answer retroactively.
 *
 * @phpstan-import-type Projection from DeclarationRelations
 */
final class MethodContributors
{
    /** @var array<string, int> Exact context key to its position in the accepted cache. */
    private array $positions = [];
    private readonly InstalledMethodProofs $proofs;

    /** @param Projection $projection */
    public function __construct(private readonly DeclarationRelations $relations, private readonly array $projection, int $depth)
    {
        $this->proofs = new InstalledMethodProofs($relations, $depth);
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
            if (isset($current[$name]) && $this->proofs->status($name, $statuses) === null) {
                return false;
            }
        }

        return true;
    }

    /** @return iterable<string> Doubt keys already use the declaration spelling chosen before apply(). */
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
                    yield $old;
                }
            }
        }
    }
}
