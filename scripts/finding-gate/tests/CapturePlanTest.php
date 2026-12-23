<?php

declare(strict_types=1);

namespace QmxFindingGate\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use QmxFindingGate\CapturePlan;
use QmxFindingGate\Corpus;
use QmxFindingGate\DeclaredSurfaces;
use QmxFindingGate\Fs;
use QmxFindingGate\GateError;
use QmxFindingGate\SyntheticTree;
use QmxFindingGate\Tsv;

final class CapturePlanTest extends TestCase
{
    private string $root;

    public static function setUpBeforeClass(): void
    {
        require_once \dirname(__DIR__) . '/classes.php';
    }

    protected function setUp(): void
    {
        $this->root = SyntheticTree::fixture(SyntheticTree::clean());
        $path = $this->root . '/finding-gate/cases/alpha/case.json';
        $case = json_decode(Fs::read($path), true, 512, \JSON_THROW_ON_ERROR);
        $case['viewAssignmentSubjects'] = ['App\\A', 'App\\B'];
        $case['renameChannelsMap'] = 'channels.tsv';
        Fs::write($path, json_encode($case, \JSON_THROW_ON_ERROR));
        Fs::write(\dirname($path) . '/channels.tsv', "from\tto\n");
        Fs::write(\dirname($path) . '/baseline-src/src/A.php', "<?php\n");
        for ($index = 0; $index < 100; ++$index) {
            Fs::write(\dirname($path) . '/src/Parallel' . $index . '.php', "<?php\n");
        }
    }

    protected function tearDown(): void
    {
        SyntheticTree::remove($this->root);
    }

    #[Test]
    public function itMapsEveryInvocationAndFileToItsExactCommand(): void
    {
        $plan = $this->plan();
        foreach (['format:json', 'show-suppressed', 'check:baseline-source', 'check:baseline', 'check:output', 'check:parallel'] as $surface) {
            self::assertSame('check', $plan->commandClassOf('case:alpha|' . $surface));
        }
        self::assertSame('rules', $plan->commandClassOf('tree|rules'));
        self::assertSame('snapshot:export', $plan->commandClassOf('tree|snapshot:export'));
        self::assertSame('directives', $plan->commandClassOf('case:alpha|directives'));
        foreach (['App\\A', 'App\\B'] as $subject) {
            self::assertSame('snapshot:views:assignment', $plan->commandClassOf('case:alpha|snapshot:views:assignment:' . $subject));
        }
        self::assertSame('case:alpha|baseline-file', $plan->invocationOf('case:alpha|exit:baseline:generate'));
        self::assertSame('case:alpha|check:output', $plan->invocationOf('case:alpha|check:output:file'));
        foreach (['baseline:update', 'baseline:cleanup', 'baseline:rename-channels'] as $command) {
            self::assertSame($command, $plan->commandClassOf('case:alpha|' . $command));
            self::assertSame('case:alpha|' . $command, $plan->invocationOf('case:alpha|' . $command . ':file'));
        }
        self::assertContains('case:alpha|stderr:format:json', $plan->artifactsOf('case:alpha|format:json'));
        self::assertNotEmpty($plan->invocations());
        self::assertSame('check:output:file', $plan->descriptorOf('case:alpha|check:output')['outputFileKind']);
    }

    #[Test]
    public function itPlansVariantAuthorityBeforeGenerationOnlyWhenTheVariantExists(): void
    {
        $views = array_column($this->plan()->invocations(), 'surface');
        self::assertContains('check:baseline-source', $views);
        self::assertLessThan(
            array_search('baseline-file', $views, true),
            array_search('check:baseline-source', $views, true),
        );
        self::assertSame(
            'case:alpha|check:baseline-source',
            $this->plan()->invocationOf('case:alpha|stderr:check:baseline-source'),
        );
        Fs::removeRecursively($this->root . '/finding-gate/cases/alpha/baseline-src');
        self::assertNotContains('check:baseline-source', array_column($this->plan()->invocations(), 'surface'));
    }

    #[Test]
    public function itAssignsEveryFindingJsonPublicationItsExactRankingSource(): void
    {
        $plan = $this->plan();
        foreach (['format:json', 'check:baseline-source', 'check:baseline'] as $source) {
            self::assertSame('case:alpha|' . $source, $plan->rankingSourceOf('case:alpha|' . $source));
        }
        foreach (['check:output:file', 'check:parallel'] as $alias) {
            self::assertSame('case:alpha|format:json', $plan->rankingSourceOf('case:alpha|' . $alias));
        }
        self::assertSame(
            ['format:json', 'check:baseline-source', 'check:baseline'],
            array_column($plan->rankingInvocations(), 'surface'),
        );
    }

    #[Test]
    public function itRefusesBorrowingRankingForProcessMetadata(): void
    {
        $this->expectException(GateError::class);
        $this->plan()->rankingSourceOf('case:alpha|stderr:format:json');
    }

    #[Test]
    public function itRefusesBorrowingRankingForAnotherJsonDocument(): void
    {
        $this->expectException(GateError::class);
        $this->plan()->rankingSourceOf('case:alpha|directives');
    }

    #[Test]
    public function itRequestsAnIntroducedSurfaceOnlyFromTheCandidate(): void
    {
        Fs::write($this->root . '/finding-gate/' . DeclaredSurfaces::INDEX, "change\tsurface\tfile\tcases\treason\nintroduced\tformat:json\t-\t*\tnew report\n");
        $plan = $this->plan();
        self::assertTrue($plan->requiredOn('case:alpha|format:json', 'candidate'));
        self::assertFalse($plan->requiredOn('case:alpha|format:json', 'reference'));
        self::assertTrue($plan->requiredOn('case:alpha|format:metrics', 'reference'));
    }

    #[Test]
    public function itPlansWithdrawalsOnlyForTheirNamedCases(): void
    {
        $alpha = $this->root . '/finding-gate/cases/alpha';
        $beta = $this->root . '/finding-gate/cases/beta';
        $case = json_decode(Fs::read($alpha . '/case.json'), true, 512, \JSON_THROW_ON_ERROR);
        $case['id'] = 'beta';
        $case['outcome'] = ['kind' => 'refusal', 'exit' => 3];
        unset($case['viewAssignmentSubjects'], $case['renameChannelsMap']);
        Fs::write($beta . '/case.json', json_encode($case, \JSON_THROW_ON_ERROR));
        Fs::write($beta . '/composer.json', '{}');
        Fs::write($beta . '/qmx.yaml', Fs::read($alpha . '/qmx.yaml'));
        Fs::write($beta . '/src/A.php', "<?php\n");
        Fs::write($this->root . '/finding-gate/' . DeclaredSurfaces::INDEX, Tsv::render(
            DeclaredSurfaces::COLUMNS,
            [
                ['introduced', 'format:json', '-', '["alpha"]', 'Add a report.'],
            ],
        ));

        $plan = $this->plan();
        $invocations = array_map(static fn(array $row): string => $row['scope'] . '|' . $row['surface'], $plan->invocations());
        self::assertContains('case:beta|format:json', $invocations);
        self::assertNull($plan->changeOf('case:beta|format:json'));
        self::assertFalse($plan->requiredOn('case:alpha|format:json', 'reference'));
        self::assertTrue($plan->requiredOn('case:beta|format:json', 'reference'));
    }

    #[Test]
    public function itRefusesAnUnknownCaptureSide(): void
    {
        $this->expectException(GateError::class);
        $this->plan()->requiredOn('case:alpha|format:json', 'other');
    }

    #[Test]
    public function itRefusesAnInvocationThatOnlyResemblesAKnownSurface(): void
    {
        $this->expectException(GateError::class);
        $this->plan()->commandClassOf('case:alpha|snapshot:views:assignment:App\\Unknown');
    }

    #[Test]
    public function itRefusesAnArtifactOutsideTheDeclaredInvocationTable(): void
    {
        $this->expectException(GateError::class);
        $this->plan()->invocationOf('case:alpha|exit:check:output:file');
    }

    #[Test]
    public function itDoesNotPlanParallelExecutionForExplicitNonPhpPaths(): void
    {
        $caseDirectory = $this->root . '/finding-gate/cases/alpha';
        $case = json_decode(Fs::read($caseDirectory . '/case.json'), true, 512, \JSON_THROW_ON_ERROR);
        $case['paths'] = [];
        for ($index = 0; $index < 100; ++$index) {
            $path = 'text-' . $index . '.txt';
            Fs::write($caseDirectory . '/' . $path, 'text');
            $case['paths'][] = $path;
        }
        Fs::removeRecursively($caseDirectory . '/baseline-src');
        Fs::write($caseDirectory . '/case.json', json_encode($case, \JSON_THROW_ON_ERROR));
        self::assertNotContains('check:parallel', array_column($this->plan()->invocations(), 'surface'));
    }

    #[Test]
    public function itCapturesHtmlOnlyAfterExplicitOptIn(): void
    {
        self::assertContains('format:html', array_column($this->plan()->invocations(), 'surface'));
        $path = $this->root . '/finding-gate/cases/alpha/case.json';
        $definition = json_decode(Fs::read($path), true, flags: \JSON_THROW_ON_ERROR);
        unset($definition['captureHtml']);
        Fs::write($path, json_encode($definition, \JSON_THROW_ON_ERROR));
        $surfaces = array_column($this->plan()->invocations(), 'surface');
        self::assertNotContains('format:html', $surfaces);
        self::assertContains('format:json', $surfaces);
        self::assertContains('format:metrics', $surfaces);
        self::assertNotContains('format:text-verbose', $surfaces);
    }

    #[Test]
    public function itGrantsEveryRecordViewOnlyTheSameExplicitPositivePair(): void
    {
        $forms = new \QmxFindingGate\PublicationForms($this->plan());
        $key = 'case:alpha|format:json';
        self::assertFalse($forms->recordsPair($key));
        self::assertFalse($forms->recordInvocation('case:alpha|exit:format:json'));
        self::assertFalse($forms->schemaPair('alpha', 'format:json'));
        self::assertTrue($forms->recordsExpected($key));
        $forms->supply('candidate', [$key => '{"violations":[]}']);
        self::assertFalse($forms->recordsPair($key));
        self::assertFalse($forms->schemaPair('alpha', 'format:json'));
        $forms->supply('reference', [$key => '{"error":"Refused input","exit_code":3}']);
        self::assertFalse($forms->recordsPair($key));
        self::assertFalse($forms->recordInvocation($key));
        $forms->supply('reference', [$key => '{"violations":[]}']);
        self::assertTrue($forms->recordsPair($key));
        self::assertTrue($forms->recordInvocation('case:alpha|exit:format:json'));
        self::assertTrue($forms->schemaPair('alpha', 'format:json'));
        foreach (['candidate', 'reference'] as $side) {
            $forms->supply($side, ['case:alpha|format:html' => '{"violations":[]}']);
        }
        self::assertFalse($forms->recordsPair('case:alpha|format:html'));
        self::assertFalse($forms->recordInvocation('case:alpha|format:html'));
    }

    #[Test]
    public function itRejectsAnUnknownCaptureEvenWhenBothBytesResembleJsonRecords(): void
    {
        $forms = new \QmxFindingGate\PublicationForms($this->plan());
        $key = 'case:unknown|format:json';
        foreach (['candidate', 'reference'] as $side) {
            $forms->supply($side, [$key => '{"violations":[]}']);
        }
        $this->expectException(GateError::class);
        $this->expectExceptionMessage('Unknown capture artifact: ' . $key);
        $forms->recordsPair($key);
    }

    private function plan(): CapturePlan
    {
        return CapturePlan::forCorpus(Corpus::load($this->root), DeclaredSurfaces::load($this->root . '/finding-gate'));
    }
}
