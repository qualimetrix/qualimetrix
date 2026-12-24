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
 * Turns one entry and one row of values into cases, each judged as if it were alone.
 *
 * @phpstan-import-type Link from CaseLinks
 *
 * @phpstan-type Named array{array<string, string>, non-empty-list<string>, array<string, array<string, list<string>>>, array<string, string>}
 */
final readonly class CaseBuilder
{
    /** No class of a case has a file, and nothing reads this name. */
    private const string FILE = 'hypothetical.php';

    public function __construct(private CaseNames $names, private ExpectedAnswers $answers, private ClassKinds $kinds) {}

    /**
     * Judges the names and answers of every row at once, so that nothing is refused halfway through a run.
     *
     * @return iterable<ExpectationCase>
     */
    public function cases(AuthoredExpectation $entry): iterable
    {
        $named = [];
        foreach ($entry->rows as $row) {
            $facts = $this->names->facts($entry, $row);
            $classes = $this->names->classes($entry, $row, $facts);
            $this->kinds->judge($facts, $entry->spot);
            $named[] = [$row, $classes, $facts, $this->answers->resolve($entry->expected, $row, \count($classes), $entry->spot)];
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
        foreach ($named as [$row, $classes, $facts, $expected]) {
            if ($entry->kinds === []) {
                yield new ExpectationCase($entry->spot->entry, $row, $classes, null, $expected, [], $this->project($classes, $facts, []));
            }
            $steps = \count($classes) - 1;
            foreach (CaseLinks::together(\count($classes), $entry->kinds, $facts) as $kinds) {
                $project = $this->project($classes, $facts, $kinds);
                foreach ($kinds as $index => $kind) {
                    yield new ExpectationCase($entry->spot->entry, $row, $classes, $kind->value, $expected, range($index * $steps + 1, ($index + 1) * $steps), $project);
                }
            }
        }
    }

    /**
     * @param non-empty-list<string> $classes
     * @param array<string, array<string, list<string>>> $facts
     * @param list<DependencyType> $kinds
     */
    private function project(array $classes, array $facts, array $kinds): HypotheticalProject
    {
        $links = CaseLinks::of($classes, $kinds, $facts);
        $interfaces = $this->kinds->interfaces($links);
        $sources = \count($classes) === 1 ? $classes : \array_slice($classes, 0, -1);
        $declarations = $external = [];
        foreach (array_unique([...$classes, ...array_keys($facts), ...array_column($links, 2)]) as $name) {
            if (isset($facts[$name]) || $this->names->areAnalysed($name)) {
                $declarations[$name] = self::declaration($name, isset($interfaces[$name]) ? ClassType::Interface_ : ClassType::Class_);
                if ($this->names->isExternal($name, \in_array($name, $sources, true))) {
                    $external[] = $name;
                }
            }
        }
        $dependencies = [];
        foreach ($links as $index => $link) {
            $dependencies[] = self::dependency($declarations[$link[0]]->declaration, $link, $index + 1);
        }

        return new HypotheticalProject(
            $dependencies,
            array_values($declarations),
            $classes,
            array_keys($facts),
            $external,
            array_map(CaseLinks::describe(...), $links),
            \count($kinds) * (\count($classes) - 1),
        );
    }

    private static function declaration(string $class, ClassType $type): ClassLikeDeclaration
    {
        return ClassLikeDeclaration::of(
            DeclarationPath::of(SymbolPath::fromClassFqn($class), RelativePath::fromString(self::FILE), DeclarationOrdinal::fromWire(0)),
            $type,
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
