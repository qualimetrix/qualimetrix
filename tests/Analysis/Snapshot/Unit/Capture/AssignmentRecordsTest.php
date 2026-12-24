<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit\Capture;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\ProjectScope\ProjectScopeJudgement;
use Qualimetrix\Analysis\Policy\Architecture\ArchitecturePolicy;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\Records\AssignmentStream;
use Qualimetrix\Analysis\Snapshot\Capture\ClosedInstall;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallAnswer;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;
use Qualimetrix\Analysis\Snapshot\Format\RecordLine;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;
use UnexpectedValueException;

#[CoversClass(AssignmentStream::class)]
#[CoversClass(ClosedInstall::class)]
final class AssignmentRecordsTest extends TestCase
{
    #[Test]
    #[TestWith([false, false])]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    public function itPreservesTheClosedQuestionSequenceWithAndWithoutEntryClauses(bool $views, bool $entries): void
    {
        $graph = self::graph();
        $policy = self::policy($views, $entries);
        $scope = new ProjectScopeJudgement();
        $binding = $policy->reset();
        $schedule = ['prepared' => false, 'queried' => false, 'paths' => null];
        $source = self::createStub(ExternalSupertypeSourceInterface::class);
        $source->method('isConfigured')->willReturn(true);
        $source->method('supertypesOf')->willReturn(ExternalSupertypes::notPlaced());
        $reference = $policy->captureAssignments($binding, $graph, $source, $scope, $schedule, 10000, 1000000);
        self::assertNotNull($reference);
        $closed = self::closed($views);
        $replay = $policy->captureAssignments($binding, $graph, $closed, $scope, $schedule, 10000, 1000000);
        self::assertNotNull($replay);
        self::assertTrue($closed->exhausted());
        self::assertTrue($reference->equivalentTo($replay));
        $stream = new AssignmentStream();
        $rows = [];
        foreach ($stream->encode($reference) as $record) {
            $rows[] = RecordLine::decode(RecordLine::encode($record));
        }
        $loaded = $stream->decode($rows, 10000, 1000000);
        $offline = self::closed($views);
        $loaded->verifyGraph($graph, $offline, [false, false, null], 10000, 1000000);
        self::assertTrue($offline->exhausted());
        self::assertTrue($reference->equivalentTo($loaded));
        self::assertSame($entries ? ['App\Page' => '?'] : [], $loaded->entryOutcomes());
        self::assertSame($views, $loaded->context('Lib\Extra') !== null);
    }

    #[Test]
    public function itRejectsAConsistentlyChangedContextAndAnswerAgainstTheClosedGraph(): void
    {
        $graph = self::graph();
        $policy = self::policy(false, true);
        $facts = $policy->captureAssignments($policy->reset(), $graph, self::closed(false), new ProjectScopeJudgement(), [
            'prepared' => false, 'queried' => false, 'paths' => null,
        ], 10000, 1000000);
        self::assertNotNull($facts);
        $stream = new AssignmentStream();
        $rows = iterator_to_array($stream->encode($facts), false);
        $parent = array_search(['value', 'Lib\Base'], $rows, true);
        self::assertIsInt($parent);
        $rows[$parent] = ['value', 'Lib\Root'];
        $rows[array_flip(array_column($rows, 0))['entryOutcomes']] = ['entryOutcomes', 0, '1'];
        $changed = $stream->decode($rows, 10000, 1000000);
        self::assertSame(['App\Page' => '1'], $changed->entryOutcomes());
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Inconsistent graph context.');
        $changed->verifyGraph($graph, self::closed(false), [false, false, null], 10000, 1000000);
    }

    private static function policy(bool $views, bool $entries): ArchitecturePolicy
    {
        $section = $views ? ['layers' => [['name' => 'app', 'extends' => 'Lib\Missing']]] : [];
        if ($entries) {
            $section['entry_points'] = [['extends' => 'Lib\Root']];
        }
        $policy = new ArchitecturePolicy(install: self::closed($views));
        $policy->replace((new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section)));

        return $policy;
    }

    private static function graph(): DependencyGraphInterface
    {
        $graph = AdjacencyGraphBuilder::typed(['App\Page' => [
            ['Lib\Base', DependencyType::Extends],
            ['Lib\Extra', DependencyType::Docblock],
        ]]);
        $edges = array_values($graph->getAllDependencies());
        $declaration = ClassLikeDeclaration::of($edges[0]->source, ClassType::Class_, false, false);

        return AdjacencyGraphBuilder::fromState($edges, [], [], array_values($graph->getAllClasses()), [$declaration]);
    }

    private static function closed(bool $views): ClosedInstall
    {
        $miss = new InstallAnswer(ExternalSupertypes::notPlaced(), null, null, null);
        $answers = ['Lib\Base' => $miss];
        $questions = [true, 'Lib\Base'];
        if ($views) {
            $answers['Lib\Extra'] = $miss;
            $questions[] = true;
            $questions[] = 'Lib\Extra';
        }

        return new ClosedInstall(new InstallEvidence(true, $answers, $questions, [], false));
    }
}
