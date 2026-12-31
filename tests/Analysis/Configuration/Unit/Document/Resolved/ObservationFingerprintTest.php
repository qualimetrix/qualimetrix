<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Configuration\Unit\Document\Resolved;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedDocument;
use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Configuration\Contract\Document\Schema\NodeSchema;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ObservationFingerprint;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedBareName;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedList;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedMap;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedOpaque;
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedScalar;
use Qualimetrix\Core\Path\AbsolutePath;
use stdClass;

#[CoversClass(ObservationFingerprint::class)]
final class ObservationFingerprintTest extends TestCase
{
    #[Test]
    public function itDistinguishesADeletedRecordFromAnUnwrittenOneWithinBudget(): void
    {
        $writer = new Provenance(ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'local.yaml'), ['rules', 'A'], 1);
        $document = new ResolvedDocument(NodeSchema::map([]), [], removals: [
            ['path' => ['rules', 'A'], 'writer' => $writer, 'effective' => true, 'previous' => []],
        ]);
        $empty = ObservationFingerprint::of(ResolvedDocument::empty(), [], 100, 1000);
        $digest = ObservationFingerprint::of($document, [], 100, 1000);
        self::assertNotNull($digest);
        self::assertNotSame($empty, $digest);
        self::assertSame($empty, ObservationFingerprint::of($document, ['rules'], 100, 1000));
        self::assertNull(ObservationFingerprint::of($document, [], 1, 1000));
    }

    #[Test]
    public function itPreservesOpaqueTypesOrderAndImportChainForNewRoots(): void
    {
        $seen = [];
        foreach ([null, false, true, 1, 1.0, '1', "\xff", [], ['a', 'bc'], ['ab', 'c'], ['x' => 1, 'y' => 2], ['y' => 2, 'x' => 1]] as $value) {
            $digest = $this->digest($this->opaque($value));
            self::assertNotNull($digest);
            self::assertNotContains($digest, $seen);
            $seen[] = $digest;
        }
        self::assertNotSame($this->digest($this->opaque(1)), $this->digest($this->opaque(1, 'other.yaml')));
    }

    #[Test]
    public function itDeclinesUnknownNodesAndNestedObjects(): void
    {
        self::assertNull($this->digest(self::createStub(ResolvedValueInterface::class)));
        self::assertNull($this->digest($this->opaque(['nested' => [new stdClass()]])));
    }

    #[Test]
    public function itPreservesTheOriginalDigestAcrossExplicitAndImplicitWrites(): void
    {
        $origin = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'base.yaml')
            ->importedThrough(ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'qmx.yaml'));
        $file = new Provenance($origin, ['future'], 0);
        $cli = new Provenance(ConfigurationOrigin::of(ConfigurationSource::CommandLine)->locatedAtAuthoredWrite('--key', 'key=value'), null, 8);
        $item = new ResolvedMap([
            'name' => new ResolvedBareName([$file]),
            'nested' => new ResolvedList([new ResolvedScalar(1.5, $cli)], [$cli]),
            'raw' => new ResolvedOpaque([['provenance' => $file, 'value' => ["\xff", null, false]]]),
        ], [$file]);
        $list = new ResolvedList([$item], [$cli]);
        $history = new ResolvedList([], [$file], [['provenance' => $file, 'value' => [1, 'a']]]);
        $resolved = new ResolvedDocument(NodeSchema::map([]), ['future' => $list, 'format' => $item, 'past' => $history]);
        $document = new ConfigurationDocument([], AbsolutePath::fromString('/project'), $resolved);

        self::assertSame('900f40fcb9d1b055f41faeea3474967235f9b6b45f7a687dd1600be3924d919b', $document->observationFingerprint(500, 10_000));
    }

    #[Test]
    public function itAdmitsExactEntriesAndStringBytesIncludingRepeatedWrites(): void
    {
        $writer = new Provenance(ConfigurationOrigin::of(ConfigurationSource::CommandLine), null, 7);
        $node = new ResolvedScalar('x', $writer);
        // Node, layer, contributor and write with their origins, two values. "future" + twice ("cli" + "x").
        self::assertNotNull($this->digest($node, 8, 14));
        self::assertNull($this->digest($node, 7, 14));
        self::assertNull($this->digest($node, 8, 13));

        // Two layer slots, two contributors and two writes, including the path and both file origins twice.
        $opaque = $this->opaque(null);
        self::assertNotNull($this->digest($opaque, 17, 78));
        self::assertNull($this->digest($opaque, 16, 78));
        self::assertNull($this->digest($opaque, 17, 77));
    }

    #[Test]
    public function itStopsBeforeProjectingAnImplicitListOrOpaqueHistory(): void
    {
        $writer = new Provenance(ConfigurationOrigin::of(ConfigurationSource::CommandLine), null, 0);
        $tail = self::createMock(ResolvedValueInterface::class);
        $tail->expects(self::never())->method('plain');
        $tail->expects(self::never())->method('contributors');
        $items = array_fill(0, 20_000, new ResolvedScalar('x', $writer));
        $items[] = $tail;
        $list = new ResolvedList($items, [$writer]);
        self::assertNull($this->digest($list, 500, 100_000));
        self::assertNull($this->digest($list, 100_000, 500));

        $writes = array_fill(0, 20_000, ['provenance' => $writer, 'value' => 1]);
        self::assertNull($this->digest(new ResolvedOpaque($writes), 500, 100_000));
        self::assertNull($this->digest($this->opaque(array_fill(0, 20_000, null)), 500, 100_000));
    }

    #[Test]
    public function itLimitsBothResolvedAndRawRecursion(): void
    {
        $writer = new Provenance(ConfigurationOrigin::of(ConfigurationSource::CommandLine), null, 0);
        $node = new ResolvedBareName([$writer]);
        $value = null;
        for ($i = 0; $i < 513; ++$i) {
            $node = new ResolvedMap(['key' => $node], [$writer]);
            $value = [$value];
        }
        self::assertNull($this->digest($node, 10_000, 100_000));
        self::assertNull($this->digest($this->opaque($value), 10_000, 100_000));
    }

    private function opaque(mixed $value, string $parent = 'qmx.yaml'): ResolvedOpaque
    {
        $origin = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'base.yaml')
            ->importedThrough(ConfigurationOrigin::of(ConfigurationSource::ConfigFile, $parent));

        return new ResolvedOpaque([
            ['provenance' => new Provenance($origin, ['future'], 0), 'value' => $value],
            ['provenance' => new Provenance(ConfigurationOrigin::of(ConfigurationSource::CommandLine), null, 1), 'value' => 'last'],
        ]);
    }

    private function digest(ResolvedValueInterface $node, int $entries = 500, int $bytes = 100_000): ?string
    {
        $resolved = new ResolvedDocument(NodeSchema::map([]), ['future' => $node]);

        return (new ConfigurationDocument([], AbsolutePath::fromString('/project'), $resolved))->observationFingerprint($entries, $bytes);
    }
}
