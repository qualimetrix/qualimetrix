<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Query\Diff;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentRead;
use Qualimetrix\Analysis\Snapshot\Query\Diff\ChangePreview;
use Qualimetrix\Analysis\Snapshot\Query\Diff\RowDiff;
use Qualimetrix\Analysis\Snapshot\Query\Diff\ViewMembership;

#[CoversClass(ViewMembership::class)]
#[CoversClass(ChangePreview::class)]
final class ViewMembershipTest extends TestCase
{
    #[Test]
    public function itComparesRecordedOwnersOnceInAnyEncounterOrderAndBoundsDisjointChanges(): void
    {
        $before = $this->views(['Z', 'C', 'Same', 'B', 'A', 'External']);
        $after = $this->views(['Y', 'External', 'X', 'W', 'Same', 'D']);
        $changes = ViewMembership::compare($before, $after, new RowDiff(2));
        foreach (['membership', 'exposes'] as $section) {
            self::assertSame(['A', 'B'], array_column($changes[$section]['removed'], 'name'));
            self::assertSame(['D', 'W'], array_column($changes[$section]['added'], 'name'));
            self::assertSame(['added' => 2, 'removed' => 2], $changes[$section]['omitted']);
        }
    }

    /** @param list<string> $names */
    private function views(array $names): AssignmentRead
    {
        $views = $this->createMock(AssignmentRead::class);
        $views->method('viewNames')->willReturn(['roles']);
        $views->method('metadata')->willReturn(['layers' => ['private', 'api']]);
        $views->expects(self::never())->method('explain');
        $views->expects(self::exactly(5))->method('exposed')
            ->with(self::anything(), 'roles', 1)
            ->willReturnCallback(static function (string $name): bool {
                self::assertNotSame('External', $name);

                return true;
            });
        $views->expects(self::once())->method('assignments')->willReturnCallback(static function () use ($names): iterable {
            foreach ($names as $name) {
                yield [
                    'viewName' => 'roles',
                    'observedName' => $name,
                    'edgeEndOnly' => $name === 'External',
                    'matches' => [['layerName' => 'api']],
                    'contenders' => [],
                    'undecided' => [],
                ];
            }
        });

        return $views;
    }
}
