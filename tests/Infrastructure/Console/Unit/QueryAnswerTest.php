<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation\GraphObservation;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyLocation;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\AssignmentEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Analysis\Snapshot\Format\LoadedSnapshot;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use Qualimetrix\Analysis\Snapshot\Format\SnapshotSummary;
use Qualimetrix\Analysis\Snapshot\Retention\HistoryCategory;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Reach\ReachQuestion;

#[CoversClass(QueryAnswer::class)]
#[CoversClass(ReachQuestion::class)]
final class QueryAnswerTest extends TestCase
{
    #[Test]
    public function itOffersJsonExportOnlyForACompleteSnapshotWhenTheFirstConsumerCannotFit(): void
    {
        $graph = self::chain();
        $facts = self::createStub(AssignmentEvidence::class);
        $facts->method('maxReachWork')->willReturn(100_000);
        $facts->method('viewNames')->willReturn([]);
        $digest = str_repeat('a', 64);
        foreach ([true, false] as $complete) {
            $id = Publication::newId(0, $digest, $digest);
            $publication = new Publication($digest, $digest, $digest, $id, 0, HistoryCategory::Explicit, null);
            $snapshot = new LoadedSnapshot($publication, [], [
                'analyzedFiles' => [$graph->input->declarations[0]->declaration->file->value()],
                'measuredFiles' => [$graph->input->declarations[0]->declaration->file->value() => true],
                'failures' => $complete ? [] : [['Broken.php', 'parse']],
                'outcomes' => [], 'roots' => [], 'generatedExcludedFiles' => [], 'excluded' => [], 'declarationLines' => [],
                'reusable' => false, 'retries' => 0, 'removedPaths' => [], 'inspectionFailures' => [], 'selection' => [], 'scope' => [],
            ], [false, false, null], new InstallEvidence(false, [], [], [], false), $graph, $facts);
            $selection = new SnapshotSelection(SnapshotSummary::describe($publication, $snapshot), $snapshot);
            try {
                ReachQuestion::ask(
                    static fn(): array => $selection->ask('consumers', ['class' => 'Node600', 'by' => 'class', 'transitive' => true], 1),
                    $selection->summary,
                );
                self::fail('A truncated consumer witness must not become an answer.');
            } catch (InvalidArgumentException $error) {
                $limit = $error->getPrevious();
                self::assertInstanceOf(ReachLimit::class, $limit);
                self::assertSame('output_bytes', $limit->dimension);
                $message = $error->getMessage();
                self::assertStringNotContainsString('Lower --limit', $message);
                if ($complete) {
                    self::assertStringContainsString('snapshot:export ' . $id . ' --format=json', $message);
                } else {
                    self::assertStringContainsString('export requires complete collection', $message);
                    foreach ([$id, 'snapshot:export', '--format=json'] as $hint) {
                        self::assertStringNotContainsString($hint, $message);
                    }
                }
            }
        }
    }

    private static function chain(): GraphObservation
    {
        // Share a single path in memory; its repeated spelling alone exceeds the preview allowance.
        $file = RelativePath::fromString(str_repeat('s', 30_000) . '.php');
        $edges = $declarations = [];
        for ($i = 0; $i < 600; ++$i) {
            $path = DeclarationPath::of(SymbolPath::fromClassFqn('Node' . $i), $file, DeclarationOrdinal::fromRank($i));
            $declarations[] = ClassLikeDeclaration::of($path, ClassType::Class_, false, false);
            $edges[] = Dependency::ofKind(
                $path,
                new LogicalClassPath(SymbolPath::fromClassFqn('Node' . ($i + 1))),
                DependencyType::New_,
                new DependencyLocation($file, $i + 1),
            );
        }
        $resolver = new UnplacedExternalClassSpelling();
        $input = (new DependencyGraphBuilder($resolver))->buildObserved($edges, $declarations)->input;
        self::assertNotNull($input);
        $graph = GraphObservation::capture($input, $resolver, 1_000_000, 500_000_000);
        self::assertNotNull($graph);

        return $graph;
    }

    #[Test]
    public function itKeepsByteNamesDistinctFromLiteralEscapesAtEveryDepth(): void
    {
        $names = ['App\Subject', 'App\Café', 'App\%80%80', "App\\\x80\x80"];
        $fields = ['status' => 'fixed snapshot'];
        $answer = new QueryAnswer($fields, ['items' => [['chainStopsAt' => $names]]], true, static fn(): array => []);
        $payload = json_decode($answer->render('json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(ProductIdentity::meta($payload['meta']['timestamp']), $payload['meta']);
        self::assertSame(['App\Subject', 'App\Café', 'App\%80%80', ['%' => 'App\%80%80']], $payload['items'][0]['chainStopsAt']);
    }
}
