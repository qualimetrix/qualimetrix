<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Git\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementSelection;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Git\Base\GitBaseSource;
use Qualimetrix\Infrastructure\Git\ChangeListing\ChangedFile;
use Qualimetrix\Infrastructure\Git\ChangeListing\ChangeStatus;
use Qualimetrix\Infrastructure\Git\Comparison\DiffEndpoints;
use Qualimetrix\Infrastructure\Git\Comparison\GitComparison;
use Qualimetrix\Infrastructure\Git\Comparison\MovementSources;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;
use Qualimetrix\Infrastructure\Git\GitReportOptions;
use Qualimetrix\Infrastructure\Git\GitScopeResolution;

#[CoversClass(GitScopeResolution::class)]
#[CoversClass(GitComparison::class)]
#[CoversClass(MovementSources::class)]
final class GitScopeResolutionTest extends TestCase
{
    #[Test]
    public function itKeepsInactiveUnavailableAndProvenEmptyDistinct(): void
    {
        $root = AbsolutePath::fromString(__DIR__);
        $local = new GitScopeResolution([], null, $root, MovementSelection::Both);
        self::assertNull($local->movement);
        self::assertNull($local->request);
        $inactive = $this->resolve([], null);
        self::assertNull($inactive->movement);
        self::assertNull($inactive->request?->movement);

        foreach ([null, [new DiffRecord('U', null, null, self::side('Unit/conflict.php'))]] as $pairs) {
            $scope = $this->resolve($pairs, MovementSelection::Moves);
            self::assertNotNull($scope->movement);
            self::assertSame($scope->movement, $scope->request?->movement);
            self::assertSame(MovementSelection::Moves, $scope->movement->selection);
            self::assertNull($scope->movement->changes);
        }

        $empty = $this->resolve([
            new DiffRecord('R', 100, self::side('Unit/a.txt'), self::side('Unit/b.txt')),
            new DiffRecord('M', null, self::side('Unit2/a.php'), self::side('Unit2/a.php')),
            new DiffRecord('C', 100, self::side('Unit/source.php'), self::side('outside.php')),
        ]);
        self::assertSame([], $empty->movement?->changes);
    }

    #[Test]
    public function itProjectsEachRenameSideAndNeverRemovesACopySource(): void
    {
        $scope = $this->resolve([
            new DiffRecord('R', 70, self::side('Unit/old/a.php'), self::side('Unit/new\\a.php', 'b')),
            new DiffRecord('R', 100, self::side('outside.php'), self::side('Unit/in.php')),
            new DiffRecord('R', 100, self::side('Unit/out.php'), self::side('outside2.php')),
            new DiffRecord('C', 100, self::side('Unit/source.php'), self::side('Unit/copy.php')),
            new DiffRecord('R', 100, self::side('Unit/a.txt'), self::side('Unit/a.php')),
            new DiffRecord('R', 100, self::side('Unit/b.php'), self::side('Unit/b.txt')),
            new DiffRecord('D', null, self::side('Unit/deleted.php'), null),
        ], MovementSelection::NewDeclarations);
        $request = $scope->movement;
        self::assertNotNull($request);
        self::assertSame($request, $scope->request?->movement);
        self::assertSame(MovementSelection::NewDeclarations, $request->selection);
        self::assertEquals(new GitBaseSource(AbsolutePath::fromString(\dirname(__DIR__))), $request->source);
        self::assertNotNull($request->changes);
        $rows = [];
        foreach ($request->changes as $change) {
            $rows[] = [$change->previous?->path->value(), $change->current?->path->value(), $change->rename];
        }
        self::assertSame([
            ['old/a.php', 'new\\a.php', true],
            [null, 'in.php', true],
            ['out.php', null, true],
            [null, 'copy.php', false],
            [null, 'a.php', true],
            ['b.php', null, true],
            ['deleted.php', null, false],
        ], $rows);
        self::assertSame(str_repeat('a', 40), $request->changes[0]->previous?->version?->key());
        self::assertSame(str_repeat('b', 40), $request->changes[0]->current?->version?->key());
    }

    #[Test]
    public function itKeepsTypeChangesAndUnknownVersionsOnTheirOwnSides(): void
    {
        $link = new DiffSide('Unit/link.php', '120000', str_repeat('c', 40));
        $scope = $this->resolve([
            new DiffRecord('T', null, $link, new DiffSide($link->path, '100755', str_repeat('b', 40))),
            new DiffRecord('A', null, null, new DiffSide('Unit/sub.php', '160000', str_repeat('d', 40))),
            new DiffRecord('M', null, new DiffSide('Unit/file.php', '100644', null), self::side('Unit/file.php')),
        ]);
        $changes = $scope->movement?->changes;
        self::assertNotNull($changes);
        self::assertFalse($changes[0]->previous?->regular);
        self::assertTrue($changes[0]->current?->regular);
        self::assertFalse($changes[0]->rename);
        self::assertNull($changes[1]->previous);
        self::assertFalse($changes[1]->current?->regular);
        self::assertSame('file.php', $changes[2]->previous?->path->value());
        self::assertNull($changes[2]->previous->version);
        self::assertSame(['link.php', 'file.php'], array_keys($scope->sourceVersions()));
    }

    #[Test]
    public function itAddsOnlyDisjointLineVersionsWithoutFillingAnUnknownMovementId(): void
    {
        $sites = [];
        foreach (['known.php', 'unknown.php', 'lines.php'] as $name) {
            $sites['Unit/' . $name] = new DiffRecord('A', null, null, self::side('Unit/' . $name, 'c'), [[1, 1]]);
        }
        $scope = $this->resolve([
            new DiffRecord('A', null, null, self::side('Unit/known.php')),
            new DiffRecord('A', null, null, new DiffSide('Unit/unknown.php', '100644', null)),
        ], MovementSelection::Both, $sites);
        $versions = $scope->sourceVersions();
        self::assertSame(['known.php', 'lines.php'], array_keys($versions));
        self::assertNotNull($scope->movement);
        self::assertNotNull($scope->movement->changes);
        self::assertSame($scope->movement->versions()['known.php'], $versions['known.php']);
        self::assertSame(str_repeat('a', 40), $versions['known.php']->key());
        self::assertSame(str_repeat('c', 40), $versions['lines.php']->key());
        self::assertSame('unknown.php', $scope->movement->changes[1]->current?->path->value());
        self::assertNull($scope->movement->changes[1]->current->version);
        self::assertCount(3, $this->resolve(null, MovementSelection::Both, $sites)->sourceVersions());
        self::assertCount(3, $this->resolve(null, null, $sites)->sourceVersions());
    }

    private static function side(string $path, string $digit = 'a'): DiffSide
    {
        return new DiffSide($path, '100644', str_repeat($digit, 40));
    }

    /**
     * @param list<DiffRecord>|null $pairs
     * @param array<string, DiffRecord> $sites
     */
    private function resolve(?array $pairs, ?MovementSelection $selection = MovementSelection::Both, array $sites = []): GitScopeResolution
    {
        $files = [];
        foreach (array_keys($sites) as $name) {
            $files[] = new ChangedFile(RelativePath::fromString(basename($name)), ChangeStatus::Added);
        }
        $comparison = new GitComparison(
            AbsolutePath::fromString(\dirname(__DIR__)),
            DiffEndpoints::resolve('HEAD', static fn(string $ref): string => str_repeat('a', 40)),
            $files,
            $pairs,
            $sites,
            new GitReportOptions(movement: $selection !== null, lines: $sites !== []),
        );

        return new GitScopeResolution([], $comparison, AbsolutePath::fromString(__DIR__), $selection);
    }
}
