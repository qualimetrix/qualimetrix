<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer;

use Qualimetrix\Analysis\Policy\Architecture\Layer\Pattern\CapturePatternCompiler;

/**
 * The set of class FQNs a namespace pattern covers, in the only shape that can
 * be compared without enumerating classes: a literal namespace prefix plus a
 * flag saying whether the prefix itself is included.
 *
 * Exists so `architecture.potential-shadow` can tell a declaration defect from
 * the documented "narrow before broad" idiom. Overlap alone is not a defect —
 * first-match-wins is the declared resolution mechanism — so the diagnostic
 * must compare the two criteria that actually matched and stay silent when the
 * winning one is strictly more specific than the shadowed one.
 *
 * {@see fromCriterion()} returns `null` for every pattern whose covered set is
 * not a plain subtree ({@code App\**\Foo}, {@code **\*Service}, capture
 * templates) and for every non-pattern criterion kind
 * (suffix / attribute / implements / extends). Such a pattern can still be the
 * narrower side: {@see strictlyContainsPattern()} compares its literal leading
 * segments with a subtree. It is never the wider side.
 *
 * Comparison mirrors {@see CapturePattern}: a wildcard-free pattern matches
 * the prefix itself and everything under it unless wrapped in `class()`.
 * An exact name is a singleton, never a subtree. A pattern ending in
 * `\**` matches only strict descendants. Other wildcard shapes are not
 * reducible to a subtree and remain incomparable.
 */
final readonly class PatternScope
{
    /**
     * @param bool $universal True for the catch-all `**`, which covers every FQN.
     * @param string $prefix Literal namespace prefix; empty when universal.
     * @param bool $strict True when the prefix itself is excluded (pattern ended in `\**`).
     */
    private function __construct(
        private bool $universal,
        private string $prefix,
        private bool $strict,
    ) {}

    /**
     * Returns the covered set of a pattern criterion, or `null` when the
     * criterion is not a namespace subtree and therefore not comparable.
     */
    public static function fromCriterion(MatchedCriterion $criterion): ?self
    {
        if ($criterion->kind !== MatchedCriterionKind::Pattern) {
            return null;
        }

        $pattern = $criterion->value;
        if ($pattern === '' || str_ends_with($pattern, '\\')) {
            return null;
        }

        // `?` and `{` / `}` make the covered set something other than a
        // subtree.
        if (preg_match('/[?\[\]{}()]/', $pattern) === 1) {
            return null;
        }

        if ($pattern === '**') {
            return new self(true, '', false);
        }

        if (preg_match('/^(.+)\\\\\*\*$/', $pattern, $matches) === 1) {
            return str_contains($matches[1], '*')
                ? null
                : new self(false, $matches[1], true);
        }

        return str_contains($pattern, '*')
            ? null
            : new self(false, $pattern, false);
    }

    /**
     * True when every FQN covered by `$other` is also covered by this scope and
     * this scope covers strictly more — i.e. `$other` is the narrower pattern.
     */
    public function strictlyContains(self $other): bool
    {
        if ($this->universal) {
            return !$other->universal;
        }

        if ($other->universal) {
            return false;
        }

        if ($this->prefix === $other->prefix) {
            return $other->strict && !$this->strict;
        }

        return str_starts_with($other->prefix, $this->prefix . '\\');
    }

    /**
     * True when this subtree contains every name the pattern can cover and more.
     * A pattern that is not itself a subtree ({@code App\Api\*Settings*\**}) covers
     * only names below its literal leading segments, so those decide containment.
     */
    public function strictlyContainsPattern(MatchedCriterion $criterion): bool
    {
        $name = $criterion->kind === MatchedCriterionKind::Pattern ? CapturePatternCompiler::exactNameOf($criterion->value) : null;
        if ($name !== null) {
            return $this->containsName($name);
        }

        $scope = self::fromCriterion($criterion);
        if ($scope !== null) {
            return $this->strictlyContains($scope);
        }

        $glob = $criterion->kind === MatchedCriterionKind::Pattern ? self::splitGlob($criterion->value) : null;
        if ($glob === null) {
            return false;
        }

        // Of an equal prefix, `**` followed by wildcards alone can still cover every
        // descendant (`App\**\*`), so it is not shown to leave any name out.
        return $this->universal || $glob['prefix'] === $this->prefix
            ? preg_match('/^\*{2,}(\\\\[*?]+)*$/', $glob['rest']) !== 1
            : str_starts_with($glob['prefix'], $this->prefix . '\\');
    }

    private function containsName(string $name): bool
    {
        return $this->universal || (!$this->strict && $name === $this->prefix) || str_starts_with($name, $this->prefix . '\\');
    }

    /** @return array{prefix: string, rest: string}|null null when the pattern has no `*` or `?`, or carries other metacharacters */
    private static function splitGlob(string $pattern): ?array
    {
        return preg_match('/^(?<prefix>(?:[^*?\[\]{}\\\\]+\\\\)*)(?<rest>[^\[\]{}]*[*?][^\[\]{}]*)$/', $pattern, $parts) === 1
            ? ['prefix' => rtrim($parts['prefix'], '\\'), 'rest' => $parts['rest']]
            : null;
    }

    public function isUniversal(): bool
    {
        return $this->universal;
    }
}
