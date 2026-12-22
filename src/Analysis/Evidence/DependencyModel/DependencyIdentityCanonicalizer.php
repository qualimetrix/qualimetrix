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
    public function __construct(private ExternalClassSpellingInterface $externalClassSpelling) {}

    /**
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $declarations
     */
    public function canonicalize(array $dependencies, array $declarations): CanonicalGraphInput
    {
        [$canonicalByFold, $mixed] = $this->spellings($dependencies, $declarations);

        return CanonicalGraphInput::project($dependencies, $declarations, $mixed, $canonicalByFold);
    }

    /**
     * Resolve names independently of endpoint rewriting and self-edge filtering.
     *
     * @param list<Dependency> $dependencies
     * @param list<ClassLikeDeclaration> $declarations
     *
     * @return array{array<string, string>, list<MixedSpelling>}
     */
    public function spellings(array $dependencies, array $declarations): array
    {
        $declaredSpellings = $this->declaredSpellings($declarations);
        [$canonicalByFold, $mixed] = $this->canonicalDeclarations($declaredSpellings);
        [$canonicalByFold, $mixed] = $this->canonicalExternalClasses($dependencies, $canonicalByFold, $mixed);

        usort($mixed, static fn(MixedSpelling $left, MixedSpelling $right): int => [$left->kind, $left->canonical] <=> [$right->kind, $right->canonical]);

        return [$canonicalByFold, $mixed];
    }

    /**
     * @param list<ClassLikeDeclaration> $declarations
     *
     * @return array<string, array<string, true>>
     */
    private function declaredSpellings(array $declarations): array
    {
        $declaredSpellings = [];
        foreach ($declarations as $declaration) {
            $spelling = $declaration->logical->symbolPath->toString();
            $declaredSpellings[ClassNameSpelling::fold($spelling)][$spelling] = true;
        }

        return $declaredSpellings;
    }

    /**
     * @param array<string, array<string, true>> $declaredSpellings
     *
     * @return array{array<string, string>, list<MixedSpelling>}
     */
    private function canonicalDeclarations(array $declaredSpellings): array
    {
        $canonicalByFold = [];
        $mixed = [];
        foreach ($declaredSpellings as $folded => $spellings) {
            $names = array_keys($spellings);
            sort($names, \SORT_STRING);
            $canonicalByFold[$folded] = $names[0];
            if (\count($names) > 1) {
                $mixed[] = new MixedSpelling('class', $names, $names[0]);
            }
        }

        return [$canonicalByFold, $mixed];
    }

    /**
     * @param list<Dependency> $dependencies
     * @param array<string, string> $canonicalByFold
     * @param list<MixedSpelling> $mixed
     *
     * @return array{array<string, string>, list<MixedSpelling>}
     */
    private function canonicalExternalClasses(
        array $dependencies,
        array $canonicalByFold,
        array $mixed,
    ): array {
        $externalSpellings = $this->externalSpellings($dependencies, $canonicalByFold);
        foreach ($externalSpellings as $folded => $spellings) {
            $names = array_keys($spellings);
            sort($names, \SORT_STRING);
            $canonical = $this->installedSpelling($names) ?? $names[0];
            $canonicalByFold[$folded] = $canonical;
            if (\count($names) > 1) {
                $mixed[] = new MixedSpelling('external', $names, $canonical);
            }
        }

        return [$canonicalByFold, $mixed];
    }

    /**
     * @param list<Dependency> $dependencies
     * @param array<string, string> $declared
     *
     * @return array<string, array<string, true>>
     */
    private function externalSpellings(array $dependencies, array $declared): array
    {
        $native = [];
        $documented = [];
        foreach ($dependencies as $dependency) {
            foreach ([$dependency->sourceLogical(), $dependency->targetLogical()] as $endpoint) {
                $spelling = $endpoint->toString();
                $folded = ClassNameSpelling::fold($spelling);
                if (isset($declared[$folded])) {
                    continue;
                }
                if ($dependency->type === DependencyType::Docblock) {
                    $documented[$folded][$spelling] = true;
                } else {
                    $native[$folded][$spelling] = true;
                }
            }
        }

        // Keep each native group intact: even a placeable PHPDoc variant cannot change its winner.
        return $native + $documented;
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
