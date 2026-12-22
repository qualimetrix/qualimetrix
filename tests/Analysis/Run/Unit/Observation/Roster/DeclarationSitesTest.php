<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Observation\Roster;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyLocationInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\GraphInputEvidence;
use Qualimetrix\Analysis\Run\Observation\Admission\ObservationBudget;
use Qualimetrix\Analysis\Run\Observation\Roster\DeclarationSites;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(DeclarationSites::class)]
#[CoversClass(ObservationBudget::class)]
final class DeclarationSitesTest extends TestCase
{
    private function path(string $name = 'A', int $rank = 0): DeclarationPath
    {
        return DeclarationPath::of(SymbolPath::forClass('', $name), RelativePath::fromString('a.php'), DeclarationOrdinal::fromRank($rank));
    }

    private function edge(DeclarationPath $path, string $file, ?int $line): Dependency
    {
        $site = self::createStub(DependencyLocationInterface::class);
        $site->method('file')->willReturn(RelativePath::fromString($file));
        $site->method('line')->willReturn($line);

        return Dependency::ofKind($path, new LogicalClassPath($path->logical), DependencyType::New_, $site);
    }

    #[Test]
    public function itJoinsRanksAndSpellingInEitherOrderAndChargesEachOccurrence(): void
    {
        $paths = [$this->path(), $this->path('A', 1), $this->path('a')];
        $classes = $subjects = $lines = [];
        foreach ($paths as $i => $path) {
            $classes[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
            $subjects[] = new SymbolInfo(MetricSubject::declaration($path), $path->file, $i + 1);
            $lines[$path->toCanonical()] = $i + 1;
        }
        $edge = $this->edge($paths[1], 'a.php', 20);
        $graph = new GraphInputEvidence([$edge, $edge], array_reverse($classes), [], []);
        $sources = ['a.php' => true];
        self::assertSame($lines, (new DeclarationSites(new ObservationBudget(8, 1584)))->join($graph, $subjects, $sources));
        self::assertNull((new DeclarationSites(new ObservationBudget(7, 1584)))->join($graph, $subjects, $sources));
        self::assertNull((new DeclarationSites(new ObservationBudget(8, 1583)))->join($graph, $subjects, $sources));
        self::assertNull((new DeclarationSites(new ObservationBudget(8, 48)))->join($graph, $subjects, $sources));
    }

    #[Test]
    #[TestWith([0, ''])]
    #[TestWith([\PHP_INT_MAX, "\xff"])]
    public function itPaysForEscapedComponentsAndBothDeclarationKeys(int $ordinal, string $namespace): void
    {
        $file = str_repeat('%', 200) . '.php';
        $path = DeclarationPath::of(SymbolPath::forClass($namespace, 'A'), RelativePath::fromString($file), DeclarationOrdinal::fromRank($ordinal));
        $class = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        $graph = new GraphInputEvidence([], [$class], [], []);
        $subjects = [new SymbolInfo(MetricSubject::declaration($path), $path->file, 1)];
        $sources = [$file => true];
        $bytes = 2 * (72 + 21 * (205 + \strlen($namespace)));

        self::assertNull((new DeclarationSites(new ObservationBudget(2, 1326)))->join($graph, $subjects, $sources));
        self::assertNull((new DeclarationSites(new ObservationBudget(2, $bytes - 1)))->join($graph, $subjects, $sources));
        self::assertSame([$path->toCanonical() => 1], (new DeclarationSites(new ObservationBudget(2, $bytes)))->join($graph, $subjects, $sources));
    }

    #[Test]
    public function itRejectsAnUnboundSiteOnEitherSide(): void
    {
        $path = $this->path();
        $class = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
        $subject = MetricSubject::declaration($path);
        $info = new SymbolInfo($subject, $path->file, 1);
        $sources = ['a.php' => true];
        $sites = new DeclarationSites(new ObservationBudget(100, 10000));
        $graph = new GraphInputEvidence([], [$class], [], []);
        self::assertNull($sites->join($graph, [$info], []));
        self::assertNull($sites->join($graph, [], $sources));
        self::assertNull($sites->join($graph, [$info, $info], $sources));
        self::assertNull($sites->join(new GraphInputEvidence([], [], [], []), [$info], $sources));
        self::assertNull($sites->join(new GraphInputEvidence([], [$class, $class], [], []), [$info], $sources));
        foreach ([null, 0, -1] as $line) {
            self::assertNull($sites->join($graph, [new SymbolInfo($subject, $path->file, $line)], $sources));
        }
        self::assertNull($sites->join($graph, [new SymbolInfo($subject, RelativePath::fromString('b.php'), 1)], $sources));
        self::assertNull($sites->join($graph, [new SymbolInfo($path->logical, $path->file, 1)], $sources));
        foreach ([$this->edge($path, 'b.php', 1), $this->edge($path, 'a.php', 0), $this->edge($path, 'a.php', null),
            $this->edge($this->path('a'), 'a.php', 1), $this->edge($this->path('A', 1), 'a.php', 1)] as $edge) {
            self::assertNull($sites->join(new GraphInputEvidence([$edge], [$class], [], []), [$info], $sources));
        }
    }
}
