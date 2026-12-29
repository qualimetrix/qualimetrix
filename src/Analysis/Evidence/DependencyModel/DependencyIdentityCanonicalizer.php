<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\MixedSpelling;

/** Folds PHP class identities while preserving exact declaration paths. */
final readonly class DependencyIdentityCanonicalizer
{
    public function __construct(
        private ExternalClassSpellingInterface $externalClassSpelling,
        private ?GraphGrowth $growth = null,
    ) {}

    /**
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $declarations
     */
    public function canonicalize(array $dependencies, array $declarations): CanonicalGraphInput
    {
        $mixed = [];
        $canonicalByFold = $this->spellings($dependencies, $declarations, $mixed);
        \assert($mixed !== null);
        usort($mixed, static fn(MixedSpelling $left, MixedSpelling $right): int => [$left->kind, $left->canonical] <=> [$right->kind, $right->canonical]);

        return CanonicalGraphInput::project($dependencies, $declarations, $mixed, $canonicalByFold);
    }

    /**
     * Resolve names independently of endpoint rewriting and self-edge filtering.
     *
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $declarations
     * @param list<MixedSpelling>|null $mixed Only live builds need diagnostics and their folded copies.
     *
     * @return array<string, string>
     */
    public function spellings(array $dependencies, array $declarations, ?array &$mixed = null): array
    {
        $canonical = [];
        foreach ($this->declaredSpellings($declarations) as $fold => $spellings) {
            $names = $this->ordered($spellings);
            $this->growth?->index(\count($canonical));
            $canonical[$fold] = $names[0];
            if ($mixed !== null && \count($names) > 1) {
                $mixed[] = new MixedSpelling('class', $names, $names[0]);
            }
        }
        [$native, $documented] = $this->externalSpellings($dependencies, $canonical);
        // A PHPDoc variant cannot change a native winner. Avoid copying both tables into a union.
        $this->resolveExternal($native, $canonical, $mixed);
        $this->resolveExternal($documented, $canonical, $mixed);
        $this->growth?->check();

        return $canonical;
    }

    /**
     * @param array<string, non-empty-array<string, true>> $groups
     * @param array<string, string> $canonical
     * @param list<MixedSpelling>|null $mixed
     */
    private function resolveExternal(array $groups, array &$canonical, ?array &$mixed): void
    {
        foreach ($groups as $fold => $spellings) {
            if (isset($canonical[$fold])) {
                continue;
            }
            $names = $this->ordered($spellings);
            $winner = $this->installedSpelling($names) ?? $names[0];
            $this->growth?->index(\count($canonical));
            $canonical[$fold] = $winner;
            if ($mixed !== null && \count($names) > 1) {
                $mixed[] = new MixedSpelling('external', $names, $winner);
            }
        }
    }

    /**
     * @param list<ClassLikeDeclaration> $declarations
     *
     * @return array<string, non-empty-array<string, true>>
     */
    private function declaredSpellings(array $declarations): array
    {
        $declaredSpellings = [];
        foreach ($declarations as $declaration) {
            $spelling = $declaration->logical->symbolPath->toString();
            $fold = ClassNameSpelling::fold($spelling);
            $this->growth?->spelling($declaredSpellings, $fold, $spelling);
            $declaredSpellings[$fold][$spelling] = true;
        }

        return $declaredSpellings;
    }

    /**
     * @param non-empty-array<string, true> $spellings
     *
     * @return non-empty-list<string>
     */
    private function ordered(array $spellings): array
    {
        if (\count($spellings) === 1) {
            return [array_key_first($spellings)];
        }
        // Sorting can convert the packed keys to buckets while the packed list is still live.
        $this->growth?->check(112 * \count($spellings));
        $names = array_keys($spellings);
        sort($names, \SORT_STRING);

        return $names;
    }

    /**
     * @param list<Dependency> $dependencies
     * @param array<string, string> $declared
     *
     * @return array{array<string, non-empty-array<string, true>>, array<string, non-empty-array<string, true>>}
     */
    private function externalSpellings(array $dependencies, array $declared): array
    {
        $native = [];
        $documented = [];
        foreach ($dependencies as $dependency) {
            $this->growth?->check();
            foreach ([$dependency->sourceLogical(), $dependency->targetLogical()] as $endpoint) {
                $spelling = $endpoint->toString();
                $folded = ClassNameSpelling::fold($spelling);
                if (isset($declared[$folded])) {
                    continue;
                }
                if ($dependency->type === DependencyType::Docblock) {
                    $this->growth?->spelling($documented, $folded, $spelling);
                    $documented[$folded][$spelling] = true;
                } else {
                    $this->growth?->spelling($native, $folded, $spelling);
                    $native[$folded][$spelling] = true;
                }
            }
        }

        return [$native, $documented];
    }

    /** @param list<string> $spellings */
    private function installedSpelling(array $spellings): ?string
    {
        foreach ($spellings as $spelling) {
            $declared = $this->externalClassSpelling->declaredSpelling($spelling);
            if ($declared !== null) {
                return $declared;
            }
        }

        return null;
    }
}
