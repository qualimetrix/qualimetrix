<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Preparation\RunPreparation;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Tests\Infrastructure\Console\Support\PreparedAnalysis;

#[CoversClass(RunPreparation::class)]
final class DeclarationPopulationTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function populations(): iterable
    {
        yield 'layer policies' => ['Policy/Architecture/Fixtures'];
        yield 'cycles' => ['Evidence/CircularDependency/Fixtures'];
    }

    #[Test]
    #[DataProvider('populations')]
    public function itObservesTheFullMetricPopulationInGraphDeclarations(string $directory): void
    {
        $root = AbsolutePath::fromString(\dirname(__DIR__, 2) . '/' . $directory);
        $fixture = PreparedAnalysis::start($root, [$root], [
            'include_generated' => true,
            'architecture' => ['layers' => [['name' => 'all', 'patterns' => ['**']]]],
        ]);
        try {
            $preparation = $fixture->container()->get(RunPreparation::class);
            self::assertInstanceOf(RunPreparation::class, $preparation);
            [$run] = $preparation->prepare($fixture->prepared()->runConfiguration);
            self::assertTrue($run->coverage->isComplete());
            $context = $run->context;
            self::assertNotNull($context->dependencyGraph);
            $logical = $exact = [];
            foreach ($context->dependencyGraph->getClassLikeDeclarations() as $fact) {
                $logical[$fact->logical->symbolPath->toCanonical()] = true;
                $exact[] = $fact->declaration->toCanonical();
            }
            self::assertNotEmpty($logical);

            $classes = $declarations = [];
            foreach ($context->metrics->allLogicalClasses() as $info) {
                $classes[] = $info->symbolPath->toCanonical();
            }
            foreach ($context->metrics->allClassDeclarations() as $info) {
                $declarations[] = $info->subject?->declarationPath()?->toCanonical();
            }
            // Callable owners can enter the metric index before an earlier empty class.
            self::assertEqualsCanonicalizing($classes, array_keys($logical));
            self::assertEqualsCanonicalizing($declarations, $exact);
        } finally {
            $fixture->close();
        }
    }
}
