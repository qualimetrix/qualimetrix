<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Qualimetrix\Analysis\Policy\Architecture\Layer\CapturePattern;
use Qualimetrix\Analysis\Policy\Architecture\Layer\CriterionOutcome;

/**
 * What one view's templates observed besides the concrete layers they became.
 *
 * No concrete layer remains to carry these facts: a template without instances,
 * an `exclude:` that met a class before its binding could become a layer, and a
 * binding whose every class an earlier layer owns.
 *
 * @phpstan-type AbsorbedTuple array{bindings: array<string, string>, takenBy: array<string, non-empty-list<string>>}
 */
final readonly class TemplateEvidence
{
    /**
     * @param list<string> $emptyTemplates Name templates without a single instance.
     * @param array<string, CriterionOutcome> $excludeOutcomes Name template => `Matches` when its `exclude:` removed
     *                                                         a class, `Undecidable` when it only went unanswered.
     * @param array<string, array<string, array<string, non-empty-list<string>>>> $absorbed Name template => instance name
     *                                                                                      => earlier layer => FQNs.
     */
    public function __construct(
        public array $emptyTemplates = [],
        public array $excludeOutcomes = [],
        public array $absorbed = [],
    ) {}

    /**
     * @param list<array<string, string>> $tuples Bindings that became layers.
     * @param list<AbsorbedTuple> $absorbed
     */
    public function with(string $template, array $tuples, CriterionOutcome $exclude, array $absorbed): self
    {
        // Bindings may differ only in a variable the name does not carry.
        $created = array_flip(array_map(static fn(array $tuple): string => CapturePattern::applySubstitution($template, $tuple), $tuples));
        $names = [];
        foreach ($absorbed as $tuple) {
            $name = CapturePattern::applySubstitution($template, $tuple['bindings']);
            if (!isset($created[$name])) {
                foreach ($tuple['takenBy'] as $layer => $classes) {
                    $names[$name][$layer] = [...($names[$name][$layer] ?? []), ...$classes];
                }
            }
        }

        return new self(
            $tuples === [] ? [...$this->emptyTemplates, $template] : $this->emptyTemplates,
            $exclude === CriterionOutcome::DoesNotMatch ? $this->excludeOutcomes : [...$this->excludeOutcomes, $template => $exclude],
            $names === [] ? $this->absorbed : [...$this->absorbed, $template => $names],
        );
    }

    /** @return list<array{name: string, template: string, takenBy: list<string>}> */
    public function absorbedBindings(): array
    {
        $bindings = [];
        foreach ($this->absorbed as $template => $names) {
            foreach ($names as $name => $owners) {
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
