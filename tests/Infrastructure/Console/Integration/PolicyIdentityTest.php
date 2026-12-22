<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\ConfigurationDocument;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ArchitecturePolicyConfiguratorInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\LayerPolicyPreparationInterface;
use Qualimetrix\Analysis\Run\Contract\Pipeline\MetricRequirement;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\CaptureRefusal;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallLimits;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Console\RunSetup\Observation\ObservedConfiguration;
use Qualimetrix\Infrastructure\Console\Snapshot\CaptureInvocation;
use Qualimetrix\Infrastructure\Console\Snapshot\SnapshotAnalysis;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ObservedConfiguration::class)]
#[CoversClass(CaptureInvocation::class)]
final class PolicyIdentityTest extends TestCase
{
    #[Test]
    #[TestWith(['original'])]
    #[TestWith(['replacement'])]
    public function itRefusesASecondResolutionBetweenConfigurationAndPreparation(string $layer): void
    {
        $directory = realpath(sys_get_temp_dir()) . '/qmx-policy-identity-' . bin2hex(random_bytes(8));
        mkdir($directory, 0o700);
        $root = AbsolutePath::fromString($directory);
        $invocation = null;
        try {
            file_put_contents($directory . '/composer.json', '{}');
            file_put_contents($directory . '/A.php', '<?php class A {}');
            $other = PreparedAnalysis::start($root, [$root], self::configuration($layer));
            $finding = $other->prepared()->findingConfiguration;
            self::assertNotNull($finding);
            $replacement = new ConfigurationDocument([], $root, $finding->document);
            $other->close();
            $fixture = PreparedAnalysis::start(
                $root,
                [$root],
                self::configuration('original'),
                static function (ContainerBuilder $container): void {
                    $container->getDefinition(SnapshotAnalysis::class)->setPublic(true);
                },
                static function (ContainerBuilder $container, ArrayInput $input) use (&$invocation): void {
                    $snapshot = $container->get(SnapshotAnalysis::class);
                    self::assertInstanceOf(SnapshotAnalysis::class, $snapshot);
                    $invocation = $snapshot->open($input, new InstallLimits(100_000, 10_000_000, 1_000_000));
                },
            );
            self::assertInstanceOf(CaptureInvocation::class, $invocation);
            $policy = $fixture->container()->get(LayerPolicyPreparationInterface::class);
            self::assertInstanceOf(ArchitecturePolicyConfiguratorInterface::class, $policy);
            $policy->replace($policy->resolve($replacement));
            $pair = $invocation->analyze($fixture->prepared()->runConfiguration, MetricRequirement::Required);
            self::assertIsArray($pair);
            self::assertTrue($pair[0]->measured->isComplete());
            self::assertSame(CaptureRefusal::Binding, $pair[1]);
        } finally {
            $invocation?->close();
            if (isset($fixture)) {
                $fixture->close();
            }
            (new Filesystem())->remove($directory);
        }
    }

    /** @return array<string, mixed> */
    private static function configuration(string $layer): array
    {
        return [
            'only_rules' => ['architecture.layer-violation'],
            'architecture' => ['layers' => [['name' => $layer, 'patterns' => ['**']]]],
        ];
    }
}
