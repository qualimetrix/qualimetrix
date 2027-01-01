<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion;

use Closure;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentLimit;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Admission\AssignmentWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipWork;
use Qualimetrix\Analysis\Policy\Architecture\Layer\TemplateLayerDefinition;

/** Admission precedes pattern splitting, capture extraction and substitution. */
final readonly class ExpansionWork
{
    public function __construct(public AssignmentWork $work) {}

    /** A single allowance across the views replayed from cached live witnesses. */
    public static function witnessBudget(): AssignmentWork
    {
        return AssignmentWork::forPlacement(failureCode: AssignmentLimit::WITNESS);
    }

    public static function refinementBudget(): AssignmentWork
    {
        return AssignmentWork::forPlacement();
    }

    /** @return (Closure(int):void)|null */
    public function checkpoint(): ?Closure
    {
        return $this->work->checkpoint;
    }

    /** A witness can grow three nested tables before any of the old buckets are released. */
    public function witnessGrowth(int $outer, int $inner = 0, int $list = 0, int $extra = 0): void
    {
        $this->work->checkpoint?->__invoke(
            AssignmentWork::growth($outer) + AssignmentWork::growth($inner) + AssignmentWork::growth($list, 16) + $extra,
        );
    }

    public function template(TemplateLayerDefinition $template, int $classes): void
    {
        $this->work->reserve(1 + $classes);
        $this->work->reserve(\count($template->variables), 1 + $classes);
        (new MembershipWork($this->work))->criteria($template->membership, 1 + $classes);
        foreach ($template->membership->patterns as $pattern) {
            // Different patterns may declare the same variable. The compiler builds
            // per-pattern name lists and an index before the first witness.
            $this->work->reserve(substr_count($pattern, '{'), 3);
        }
        $this->work->bytes(\strlen($template->nameTemplate));
        $this->work->reserve(\count($template->exposedPatterns ?? []));
        foreach ($template->exposedPatterns ?? [] as $pattern) {
            $this->work->bytes(\strlen($pattern));
        }
    }

    public function witness(TemplateLayerDefinition $template, string $fqn): void
    {
        $length = \strlen($fqn);
        foreach ($template->membership->patterns as $pattern) {
            $captures = substr_count($pattern, '{');
            if ($captures > 0) {
                $this->work->reserve($captures);
                // The full match and all non-overlapping captured segments.
                $this->work->bytes($length, 2);
            }
        }
        $patterns = $template->membership->exclude->patterns ?? [];
        $size = 32 * \count($patterns);
        foreach ($patterns as $pattern) {
            $this->substitution($pattern, $length);
            $size += \strlen($pattern) + $length * substr_count($pattern, '{') + 40;
        }
        $this->work->checkMemory($size);
    }

    public function binding(int $count): void
    {
        $this->work->growing($count);
    }

    /**
     * One additional match, including the two candidate maps and the retained open clauses.
     *
     * @param list<string> ...$clauses
     */
    public function candidate(int $count, int $nameLength, array ...$clauses): void
    {
        $this->work->reserve(1, upcoming: 32_768 + 2 * AssignmentWork::growth($count) + 32 * $nameLength);
        foreach ($clauses as $patterns) {
            $this->work->reserve(\count($patterns));
            foreach ($patterns as $pattern) {
                $this->work->checkMemory(32_768 + 32 * $nameLength + 16 * \strlen($pattern));
            }
        }
    }

    /** Reserve the extra substitution and the per-template index before retaining a conditional witness. */
    public function conditional(string $template, string $fqn, int $count): void
    {
        $length = \strlen($template) + substr_count($template, '{') * \strlen($fqn);
        $this->work->bytes($length, 3);
        $this->work->bytes(\strlen($fqn));
        $this->work->reserve(1, upcoming: 1024 + 3 * $length + AssignmentWork::growth($count));
    }

    /** @param list<LayerDefinition> $earlier Every earlier layer is asked about each witness. */
    public function precedence(array $earlier): void
    {
        // The answer, the matches and the open questions of one walk.
        $this->work->reserve(\count($earlier), 4);
        $membership = new MembershipWork($this->work);
        foreach ($earlier as $layer) {
            $membership->scan($layer->membership, 1);
        }
    }

    /** @param array<string,string> $tuple */
    public function tuple(TemplateLayerDefinition $template, array $tuple): void
    {
        $this->work->reserve(1 + \count($tuple), 4);
        // Instantiation validates the copied non-pattern lists and named types too.
        (new MembershipWork($this->work))->criteria($template->membership, 1);
        $longest = 0;
        $keyBytes = 0;
        foreach ($tuple as $name => $value) {
            $longest = max($longest, \strlen($value));
            $part = \strlen($name) + \strlen($value) + 2;
            $this->work->bytes($part, 2);
            $keyBytes += $part;
        }
        // Deduplication sorts a copy, then joins one list of key fragments.
        $this->work->checkMemory(152 * \count($tuple) + 2 * $keyBytes);
        $this->substitution($template->nameTemplate, $longest);
        // LayerDefinition validates before the private binding can discard its error.
        // Its message includes one expanded name, the fixed grammar and wording.
        $this->work->bytes(256);
        $this->work->bytes(\strlen($template->nameTemplate));
        $this->work->bytes($longest, substr_count($template->nameTemplate, '{'));
        foreach ([$template->membership->patterns, $template->membership->exclude->patterns ?? [], $template->exposedPatterns ?? []] as $patterns) {
            $this->work->reserve(\count($patterns));
            foreach ($patterns as $pattern) {
                $this->substitution($pattern, $longest);
            }
        }
    }

    private function substitution(string $pattern, int $length): void
    {
        $size = \strlen($pattern);
        $this->work->bytes($size);
        $captures = substr_count($pattern, '{');
        $this->work->bytes($length, $captures);
        // Both components now fit the same remaining-byte allowance.
        (new MembershipWork($this->work))->compilation($size + $length * $captures, 1);
    }
}
