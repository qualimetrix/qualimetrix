<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;

/**
 * What one view's templates observed besides the concrete layers they became.
 *
 * No concrete layer remains to carry these facts: a template without instances,
 * an `exclude:` that met a class before its binding could become a layer, and a
 * binding whose every class an earlier layer owns.
 *
 * @phpstan-import-type Observation from WitnessTally
 */
final readonly class TemplateEvidence
{
    /**
     * @param list<string> $emptyTemplates Name templates without a single instance.
     * @param array<string, CriterionOutcome> $excludeOutcomes Name template => `Matches` when its `exclude:` removed
     *                                                         a class, `Undecidable` when it only went unanswered.
     * @param array<string, array<string, array<string, non-empty-list<string>>>> $absorbed Name template => instance name
     *                                                                                      => earlier layer => FQNs.
     * @param array<string, array<string, true>> $excluded Name template => names of instances the `exclude:` took classes from.
     * @param (Closure():\Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet)|null $placementClasses Live only; saved assignment replay retains ordinary precedence.
     */
    public function __construct(
        public array $emptyTemplates = [],
        public array $excludeOutcomes = [],
        public array $absorbed = [],
        private array $excluded = [],
        public bool $uncertainPrecedence = false,
        public ?Closure $placementClasses = null,
    ) {}

    /** @param Closure():\Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet $classes */
    public function forPlacement(Closure $classes): self
    {
        return new self($this->emptyTemplates, $this->excludeOutcomes, $this->absorbed, $this->excluded, $this->uncertainPrecedence, $classes);
    }

    /**
     * @param Observation $observation
     * @param (Closure(int):void)|null $checkpoint
     */
    public function with(string $template, array $observation, ?Closure $checkpoint = null): self
    {
        ['tuples' => $tuples, 'exclude' => $exclude, 'absorbed' => $absorbed] = $observation;
        $nameOf = static function (array $tuple) use ($template, $checkpoint): string {
            $checkpoint?->__invoke(\strlen($template) + substr_count($template, '{') * max([0, ...array_map(strlen(...), $tuple)]));

            return CapturePattern::applySubstitution($template, $tuple);
        };
        // Bindings may differ only in a variable the name does not carry.
        $checkpoint?->__invoke(32 * \count($tuples));
        $created = array_map($nameOf, $tuples);
        $checkpoint?->__invoke(80 * \count($created));
        $created = array_flip($created);
        $names = self::absorbedNames($absorbed, $created, $nameOf, $checkpoint);
        $checkpoint?->__invoke(32 * \count($observation['excluded']));
        $excluded = array_map($nameOf, $observation['excluded']);
        $checkpoint?->__invoke(80 * (\count($excluded) + \count($this->excluded) + \count($this->absorbed) + \count($this->excludeOutcomes)) + 32 * \count($this->emptyTemplates));

        return new self(
            $tuples === [] ? [...$this->emptyTemplates, $template] : $this->emptyTemplates,
            $exclude === CriterionOutcome::DoesNotMatch ? $this->excludeOutcomes : [...$this->excludeOutcomes, $template => $exclude],
            $names === [] ? $this->absorbed : [...$this->absorbed, $template => $names],
            [...$this->excluded, $template => array_fill_keys($excluded, true)],
            $this->uncertainPrecedence || isset($observation['uncertainPrecedence']),
        );
    }

    /**
     * @param list<array{bindings:array<string,string>,takenBy:array<string,non-empty-list<string>>}> $absorbed
     * @param array<array-key,int> $created
     * @param Closure(array<string,string>):string $nameOf
     * @param (Closure(int):void)|null $checkpoint
     *
     * @return array<string,array<string,non-empty-list<string>>>
     */
    private static function absorbedNames(array $absorbed, array $created, Closure $nameOf, ?Closure $checkpoint): array
    {
        $names = [];
        foreach ($absorbed as $tuple) {
            $name = $nameOf($tuple['bindings']);
            if (!isset($created[$name])) {
                foreach ($tuple['takenBy'] as $layer => $classes) {
                    $existing = $names[$name][$layer] ?? [];
                    $checkpoint?->__invoke(
                        80 * (\count($names) + \count($names[$name] ?? []))
                        + 32 * (\count($existing) + \count($classes)),
                    );
                    $names[$name][$layer] = [...$existing, ...$classes];
                }
            }
        }

        return $names;
    }

    /**
     * @param (Closure(int):void)|null $checkpoint
     *
     * @return list<array{name: string, template: string, takenBy: list<string>}>
     */
    public function absorbedBindings(?Closure $checkpoint = null): array
    {
        $bindings = [];
        foreach ($this->absorbed as $template => $names) {
            foreach ($names as $name => $owners) {
                $checkpoint?->__invoke(64 * \count($owners) + 32 * \count($bindings));
                $bindings[] = ['name' => (string) $name, 'template' => $template, 'takenBy' => array_map(strval(...), array_keys($owners))];
            }
        }

        return $bindings;
    }

    /** Whether the template's `exclude:` met a class it removed or could not answer about. */
    public function excludeSpoke(string $template): bool
    {
        return isset($this->excludeOutcomes[$template]);
    }

    public function excludeRemoved(string $template): bool
    {
        return ($this->excludeOutcomes[$template] ?? null) === CriterionOutcome::Matches;
    }

    /** Whether the template's `exclude:` removed a class that would have belonged to this instance. */
    public function excludedFrom(string $template, string $name): bool
    {
        return isset($this->excluded[$template][$name]);
    }

    /**
     * The layer a mistyped instance name most likely means. Only the captured
     * parts are compared: what the template writes itself is equal by
     * construction and would make unlike contexts look close.
     *
     * @param list<string> $layers
     */
    public function closest(string $template, string $name, array $layers): ?string
    {
        $pattern = CapturePattern::compile($template);
        $written = $pattern->match($name) ?? [];
        $best = null;
        $bestDistance = \PHP_INT_MAX;
        foreach ($layers as $layer) {
            $distance = self::distance($written, $pattern->match($layer));
            if ($distance !== null && $distance < $bestDistance) {
                [$best, $bestDistance] = [$layer, $distance];
            }
        }

        return $best;
    }

    /**
     * @param array<string, string> $written
     * @param array<string, string>|null $candidate
     *
     * @return ?int Null when some captured part is not a plausible misspelling.
     */
    private static function distance(array $written, ?array $candidate): ?int
    {
        $total = 0;
        foreach ($written as $variable => $value) {
            $other = $candidate[$variable] ?? null;
            if ($other === null) {
                return null;
            }
            $distance = levenshtein(strtolower($value), strtolower($other));
            // Two letters allow none, five allow a transposition.
            if ($distance > min(3, intdiv(2 * min(\strlen($value), \strlen($other)), 5))) {
                return null;
            }
            $total += $distance;
        }

        return $total;
    }

    /** @return array<string, non-empty-list<string>> Earlier layer => every class it took from the template's absorbed bindings. */
    public function takenFrom(string $template): array
    {
        $taken = [];
        foreach ($this->absorbed[$template] ?? [] as $owners) {
            foreach ($owners as $layer => $classes) {
                $taken[$layer] = [...($taken[$layer] ?? []), ...$classes];
            }
        }

        return $taken;
    }
}
