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
use Qualimetrix\Analysis\Configuration\Document\Resolved\ResolvedOpaque;
use Qualimetrix\Core\Path\AbsolutePath;
use stdClass;

#[CoversClass(ObservationFingerprint::class)]
final class ObservationFingerprintTest extends TestCase
{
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

    private function opaque(mixed $value, string $parent = 'qmx.yaml'): ResolvedOpaque
    {
        $origin = ConfigurationOrigin::of(ConfigurationSource::ConfigFile, 'base.yaml')
            ->importedThrough(ConfigurationOrigin::of(ConfigurationSource::ConfigFile, $parent));

        return new ResolvedOpaque([
            ['provenance' => new Provenance($origin, ['future'], 0), 'value' => $value],
            ['provenance' => new Provenance(ConfigurationOrigin::of(ConfigurationSource::CommandLine), null, 1), 'value' => 'last'],
        ]);
    }

    private function digest(ResolvedValueInterface $node): ?string
    {
        $resolved = new ResolvedDocument(NodeSchema::map([]), ['future' => $node]);

        return (new ConfigurationDocument([], AbsolutePath::fromString('/project'), $resolved))->observationFingerprint();
    }
}
