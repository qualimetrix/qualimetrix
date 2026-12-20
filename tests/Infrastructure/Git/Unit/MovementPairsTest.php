<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Git\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Git\ChangeListing\NameStatusRecord;
use Qualimetrix\Infrastructure\Git\Comparison\ChangedPaths;
use Qualimetrix\Infrastructure\Git\Comparison\DiffEndpoints;
use Qualimetrix\Infrastructure\Git\Comparison\MovementPairs;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffSide;

#[CoversClass(MovementPairs::class)]
final class MovementPairsTest extends TestCase
{
    #[Test]
    public function itEnrichesOnlyMatchingUnknownDestinationsInOriginalOrder(): void
    {
        $head = DiffEndpoints::resolve('HEAD', static fn(string $ref): string => str_repeat('a', 40));
        $paths = ChangedPaths::listed([
            new NameStatusRecord('A', 'new.php', null),
            new NameStatusRecord('A', 'known.php', null),
            new NameStatusRecord('D', 'gone.php', null),
        ]);
        $source = new DiffSide('123', '100644', str_repeat('1', 40));
        $target = new DiffSide('new.php', '100755', null);
        $version = new DiffSide('new.php', '100755', str_repeat('2', 40));
        $known = new DiffRecord('R', 100, new DiffSide('a.txt', '100644', $source->id), new DiffSide('known.php', '100644', $source->id));
        $deleted = new DiffRecord('D', null, new DiffSide('gone.php', '100644', $source->id), null);
        $other = new DiffRecord('A', null, null, new DiffSide('other.txt', '100644', null));
        $unknown = new DiffRecord('R', 68, $source, $target);
        $pairs = [$known, $deleted, $unknown, $other];
        self::assertTrue($paths->agreesWith($pairs));
        self::assertFalse($paths->agreesWith([$known, $unknown, $other]));
        self::assertEqualsCanonicalizing(['123', 'new.php', 'a.txt', 'known.php'], $paths->patchPaths($pairs));
        $proof = new DiffRecord('R', 68, $source, $version, [[1, 2]]);
        $changed = new DiffRecord('A', null, null, new DiffSide('known.php', '100644', $version->id));
        foreach ([[$proof], [$proof, $changed]] as $metadata) {
            $result = MovementPairs::enrich($paths, $pairs, $metadata, $head);
            self::assertEquals([$known, $deleted, new DiffRecord('R', 68, $source, $version), $other], $result);
            self::assertSame($known, $result[0]);
        }

        foreach ([
            [],
            [$proof, $proof],
            [new DiffRecord('R', 69, $source, $version)],
            [new DiffRecord('C', 68, $source, $version)],
            [new DiffRecord('R', 68, new DiffSide('other.txt', $source->mode, $source->id), $version)],
            [new DiffRecord('R', 68, new DiffSide('123', '100755', $source->id), $version)],
            [new DiffRecord('R', 68, new DiffSide('123', $source->mode, $version->id), $version)],
            [new DiffRecord('R', 68, $source, new DiffSide('new.php', '100644', $version->id))],
            [new DiffRecord('R', 68, $source, new DiffSide('else.php', '100755', $version->id))],
            [$unknown],
        ] as $conflict) {
            self::assertSame($pairs, MovementPairs::enrich($paths, $pairs, $conflict, $head));
        }
    }
}
