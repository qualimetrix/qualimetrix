<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Names;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyFactsInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Core\Symbol\SymbolPath;

/** Share one immutable spelling inventory between identical header cuts within a binding. */
final class BoundNames
{
    /** @var array<string,true>|null */
    private ?array $conflicts = null;
    /** @var array{array<string,string>, array<string,string>} */
    private array $maps;

    private function __construct(public readonly ?DependencyFactsInterface $graph, public readonly ?NameSpellingIndex $index) {}

    /** @param list<SymbolPath> $classes */
    public static function forGraph(?DependencyFactsInterface $graph, array $classes, ?AssignmentWork $work): self
    {
        return new self($graph, $graph === null ? null : new NameSpellingIndex($graph, $classes, $work));
    }

    /**
     * @param list<SymbolPath> $classes
     * @param array<string,true> $conflicts
     */
    public function project(DependencyFactsInterface $original, DependencyFactsInterface $cut, array $classes, array $conflicts, ?AssignmentWork $work): self
    {
        if ($this->graph === $original && $this->conflicts === $conflicts) {
            // Charge the same prefix work regardless of which validator ran first.
            foreach ($this->maps[0] as $spelling) {
                $work?->prefixes($spelling);
            }
            return new self($cut, new NameSpellingIndex($cut, $classes, $work, $this->maps));
        }
        $index = new NameSpellingIndex($cut, $classes, $work);
        if ($this->graph === $original && $this->conflicts === null) {
            $this->conflicts = $conflicts;
            $this->maps = [$index->spellings, $index->prefixSpellings];
        }
        return new self($cut, $index);
    }
}
