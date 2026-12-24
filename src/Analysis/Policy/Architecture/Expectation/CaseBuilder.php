<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\AttributeSite;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\ExpectationCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation\HypotheticalProject;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;

/**
 * Turns one entry, one row of values and one kind into a project of its own.
 *
 * @phpstan-import-type Link from CaseLinks
 *
 * @phpstan-type Named array{array<string, string>, non-empty-list<string>, array<string, array<string, list<string>>>}
 */
final readonly class CaseBuilder
{
    /** No class of a case has a file, and nothing reads this name. */
    private const string FILE = 'hypothetical.php';

    public function __construct(private CaseNames $names) {}

    /**
     * Judges the names of every row at once, so that nothing is refused halfway through a run.
     *
     * @return iterable<ExpectationCase>
     */
    public function cases(AuthoredExpectation $entry): iterable
    {
        $named = [];
        foreach ($entry->rows as $row) {
            $facts = $this->names->facts($entry, $row);
            $named[] = [$row, $this->names->classes($entry, $row, $facts), $facts];
        }

        return $this->build($entry, $named);
    }

    /**
     * @param list<Named> $named
     *
     * @return iterable<ExpectationCase>
     */
    private function build(AuthoredExpectation $entry, array $named): iterable
    {
        foreach ($named as [$row, $classes, $facts]) {
            foreach ($entry->kinds === [] ? [null] : $entry->kinds as $kind) {
                $links = CaseLinks::of($classes, $kind, $facts);
                yield new ExpectationCase(
                    $entry->spot->entry,
                    $row,
                    $classes,
                    $kind?->value,
                    array_map(static fn(string $answer): string => Placeholders::fill($answer, $row), $entry->expected),
                    array_map(CaseLinks::describe(...), $links),
                    $this->project($classes, $facts, $links),
                );
            }
        }
    }

    /**
     * @param non-empty-list<string> $classes
     * @param array<string, array<string, list<string>>> $facts
     * @param list<Link> $links
     */
    private function project(array $classes, array $facts, array $links): HypotheticalProject
    {
        $declarations = $unstated = [];
        foreach (array_unique([...$classes, ...array_keys($facts), ...array_column($links, 2)]) as $name) {
            if (isset($facts[$name]) || $this->names->areAnalysed($name)) {
                $declarations[$name] = self::declaration($name);
            }
            if (isset($declarations[$name]) && !isset($facts[$name])) {
                $unstated[] = $name;
            }
        }
        $dependencies = [];
        foreach ($links as $index => $link) {
            $dependencies[] = self::dependency($declarations[$link[0]]->declaration, $link, $index + 1);
        }

        return new HypotheticalProject($dependencies, array_values($declarations), $classes, $unstated);
    }

    private static function declaration(string $class): ClassLikeDeclaration
    {
        return ClassLikeDeclaration::of(
            DeclarationPath::of(SymbolPath::fromClassFqn($class), RelativePath::fromString(self::FILE), DeclarationOrdinal::fromWire(0)),
            ClassType::Class_,
            false,
            false,
        );
    }

    /** @param Link $link */
    private static function dependency(DeclarationPath $source, array $link, int $number): Dependency
    {
        [, $kind, $target, $site] = $link;
        $path = new LogicalClassPath(SymbolPath::fromClassFqn($target));
        $at = new LinkSite($source->file, $number);

        return match (true) {
            $site instanceof AttributeSite => Dependency::ofAttribute($source, $path, $at, $site, false),
            \in_array($kind, [DependencyType::Extends, DependencyType::Implements, DependencyType::TraitUse], true) => Dependency::ofClassLike($source, $path, $kind, $at, false, false),
            default => Dependency::ofKind($source, $path, $kind, $at),
        };
    }
}
