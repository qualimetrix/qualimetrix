<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Movement\Pairing;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Core\Symbol\ClassNameSpelling;
use Qualimetrix\Core\Symbol\DeclarationPath;

final class DeclarationIndex
{
    private const int SAMPLE_LIMIT = 10;

    /** @var array<string, ClassLikeDeclaration> */
    private array $byName = [];

    /** @var array<string, ClassLikeDeclaration|null> Null marks a multi-declaration file. */
    private array $byFile = [];

    /** @var array<string, DeclarationPath> */
    private array $duplicates = [];

    /** @param list<ClassLikeDeclaration> $declarations */
    public function __construct(array $declarations)
    {
        foreach ($declarations as $fact) {
            $file = $fact->declaration->file->value();
            $this->byFile[$file] = \array_key_exists($file, $this->byFile) ? null : $fact;
            $name = self::name($fact);
            if (isset($this->byName[$name])) {
                $first = $this->duplicates[$name] ?? $this->byName[$name]->declaration;
                $this->duplicates[$name] = strcmp($first->toCanonical(), $fact->declaration->toCanonical()) < 0
                    ? $first : $fact->declaration;
            }

            $this->byName[$name] = $fact;
        }
    }

    public function duplicateCount(): int
    {
        return \count($this->duplicates);
    }

    /** @return list<DeclarationPath> */
    public function samples(): array
    {
        ksort($this->duplicates, \SORT_STRING);

        return array_values(\array_slice($this->duplicates, 0, self::SAMPLE_LIMIT));
    }

    public function matching(ClassLikeDeclaration $fact): ?ClassLikeDeclaration
    {
        return $this->byName[self::name($fact)] ?? null;
    }

    public function onlyDeclaration(string $file): ?ClassLikeDeclaration
    {
        return $this->byFile[$file] ?? null;
    }

    private static function name(ClassLikeDeclaration $fact): string
    {
        return ClassNameSpelling::fold($fact->declaration->logical->toString());
    }
}
