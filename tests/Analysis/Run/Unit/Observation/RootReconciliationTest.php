<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Run\Unit\Observation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Collection\SourceReader;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceOutcome;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisCoverage;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailure;
use Qualimetrix\Analysis\Run\Contract\Coverage\AnalysisFailureKind;
use Qualimetrix\Analysis\Run\Discovery\GeneratedFileFilter;
use Qualimetrix\Analysis\Run\Discovery\Observation\InventoryBudget;
use Qualimetrix\Analysis\Run\Discovery\Observation\RootSurvey;
use Qualimetrix\Analysis\Run\Observation\RootReconciliation;
use Qualimetrix\Analysis\Run\Source\RequiredHeaders;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(RootReconciliation::class)]
final class RootReconciliationTest extends TestCase
{
    private AbsolutePath $project;

    protected function setUp(): void
    {
        $root = sys_get_temp_dir() . '/qmx-reconcile-' . bin2hex(random_bytes(6));
        mkdir($root);
        $this->project = AbsolutePath::fromString($root)->canonicalize();
        file_put_contents($root . '/A.php', '<?php function a() {}');
        file_put_contents($root . '/B.php', "<?php\n// @generated");
        file_put_contents($root . '/C.php', '<?php class C {}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->project->value());
    }

    private function read(string $path): SourceOutcome
    {
        $file = new SplFileInfo($path);
        $slot = SourceReader::capture('test', 0, $file, $this->project);
        self::assertIsString((new SourceReader())->read($file, $slot, $proof));
        self::assertNotNull($proof);
        $answer = SourceOutcome::forResult($slot, null, $proof);
        self::assertNotNull($answer);

        return $answer;
    }

    #[Test]
    public function itSeparatesVerifiedGeneratedAndOmittedFilesFromFunctionOnlyInputs(): void
    {
        $before = RootSurvey::capture($this->project, ['.']);
        $a = $before->files['A.php']['canonicalPath'];
        $headers = new RequiredHeaders($before->files, $this->project, new GeneratedFileFilter());
        self::assertFalse($headers->isGenerated(new SplFileInfo($a)));
        self::assertTrue($headers->isGenerated(new SplFileInfo($before->files['B.php']['canonicalPath'])));
        $answer = $this->read($a);
        $coverage = new AnalysisCoverage([RelativePath::fromString('A.php')], [RelativePath::fromString('B.php')], []);
        $check = new RootReconciliation($before, RootSurvey::capture($this->project, ['.']), new InventoryBudget());
        $check->reconcile($coverage, ['A.php' => $a], [$a => $answer], GeneratedFilePolicy::Exclude, $headers);
        self::assertSame(['A.php' => 'analyzed', 'B.php' => 'generated', 'C.php' => 'omitted'], $check->result()->files);
        self::assertSame([], $check->result()->gaps);
    }

    #[Test]
    public function itRequiresParserProofEvenWhenTheOriginalBytesAreRestored(): void
    {
        $before = RootSurvey::capture($this->project, ['.']);
        $a = $before->files['A.php']['canonicalPath'];
        $answer = $this->read($a);
        $substitution = (new SourceReader(static fn($stream): string => str_replace('a()', 'b()', (string) stream_get_contents($stream))));
        $substitution->read(new SplFileInfo($a), $answer->slot, $proof);
        self::assertNotNull($proof);
        $changed = SourceOutcome::forResult($answer->slot, null, $proof);
        self::assertNotNull($changed);
        $failure = new AnalysisFailure(RelativePath::fromString('B.php'), AnalysisFailureKind::UnreadableFile, 'late inspection');
        $coverage = new AnalysisCoverage([RelativePath::fromString('A.php')], [], [$failure]);
        foreach ([[], [$a => $changed], [$a => $answer]] as $answers) {
            $check = new RootReconciliation($before, RootSurvey::capture($this->project, ['.']), new InventoryBudget());
            $check->reconcile($coverage, ['A.php' => $a], $answers, GeneratedFilePolicy::Include, null);
            $result = $check->result();
            self::assertSame($answers === [$a => $answer], isset($result->files['A.php']));
            self::assertSame($answers !== [$a => $answer], isset($result->gaps['A.php']));
            self::assertArrayHasKey('B.php', $result->gaps);
            self::assertSame('omitted', $result->files['C.php']);
        }
    }
}
