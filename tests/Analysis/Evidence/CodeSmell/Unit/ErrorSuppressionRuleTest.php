<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\ErrorSuppressionOptions;
use Qualimetrix\Analysis\Evidence\CodeSmell\ErrorSuppressionRule;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricRepositoryInterface;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Rule\AnalysisContext;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolInfo;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(ErrorSuppressionRule::class)]
final class ErrorSuppressionRuleTest extends TestCase
{
    #[Test]
    public function itExposesItsRuleNameAndDescription(): void
    {
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions());

        self::assertSame('code-smell.error-suppression', $rule->getName());
        self::assertSame('Detects usage of error suppression operator (@)', $rule::getDescription());
    }

    #[Test]
    public function itDeclaresItsOptionsClass(): void
    {
        self::assertSame(ErrorSuppressionOptions::class, ErrorSuppressionRule::getOptionsClass());
    }

    #[Test]
    public function itSkipsAnalysisWhenDisabled(): void
    {
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions(enabled: false));

        $repository = $this->createMock(MetricRepositoryInterface::class);
        $repository->expects(self::never())->method('all');

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itReturnsNoFindingsWhenNoSmellWasCollected(): void
    {
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions());

        $symbolPath = SymbolPath::forFile(RelativePath::fromString('src/Clean.php'));
        $fileInfo = new SymbolInfo($symbolPath, RelativePath::fromString('src/Clean.php'), null);

        $metricBag = new MetricBag();

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => $level === SymbolLevel::File ? [$fileInfo] : []);
        $repository->method('get')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);

        self::assertSame([], $rule->analyze($context));
    }

    #[Test]
    public function itReportsAWarningForEachCollectedSuppression(): void
    {
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions());

        $symbolPath = SymbolPath::forFile(RelativePath::fromString('src/Smelly.php'));
        $fileInfo = new SymbolInfo($symbolPath, RelativePath::fromString('src/Smelly.php'), null);

        $metricBag = (new MetricBag())
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 8])
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 22]);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => $level === SymbolLevel::File ? [$fileInfo] : []);
        $repository->method('get')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(2, $findings);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame(8, $findings[0]->location->line);
        self::assertSame(22, $findings[1]->location->line);
        self::assertSame('code-smell.error-suppression', $findings[0]->ruleName);
        self::assertSame(1.0, $findings[0]->metricValue);
    }

    /**
     * Pins `occurrence` to `SMELL_TYPE` read off a finding produced by
     * {@see ErrorSuppressionRule::analyze()} itself, so a future edit to
     * `SMELL_TYPE` reddens this test even though it looks like a
     * same-shaped refactor of the `codeSmell.{$type}` bag key
     * `AbstractCodeSmellRule::analyze()` shares with every other
     * code-smell rule.
     */
    #[Test]
    public function itKeysOccurrenceToItsOwnSmellType(): void
    {
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions());

        $symbolPath = SymbolPath::forFile(RelativePath::fromString('src/Smelly.php'));
        $fileInfo = new SymbolInfo($symbolPath, RelativePath::fromString('src/Smelly.php'), null);

        $metricBag = (new MetricBag())
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 8]);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => $level === SymbolLevel::File ? [$fileInfo] : []);
        $repository->method('get')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(
            OccurrenceKey::semantic('error_suppression', [
                'type' => 'error_suppression',
                'extra' => '',
                'hasExtra' => false,
                'promoted' => false,
                'hasPromoted' => false,
            ])->value,
            $findings[0]->occurrenceKey?->value,
        );
    }

    #[Test]
    public function itIncludesTheSuppressedFunctionNameInTheMessage(): void
    {
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions());

        $symbolPath = SymbolPath::forFile(RelativePath::fromString('src/File.php'));
        $fileInfo = new SymbolInfo($symbolPath, RelativePath::fromString('src/File.php'), null);

        $metricBag = (new MetricBag())
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 10, 'extra' => 'fopen']);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => $level === SymbolLevel::File ? [$fileInfo] : []);
        $repository->method('get')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame('Error suppression (@) on fopen() - handle errors explicitly', $findings[0]->message);
    }

    #[Test]
    public function itFiltersOutAllowedFunctionsFromFindings(): void
    {
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions(
            allowedFunctions: ['fopen', 'unlink'],
        ));

        $symbolPath = SymbolPath::forFile(RelativePath::fromString('src/File.php'));
        $fileInfo = new SymbolInfo($symbolPath, RelativePath::fromString('src/File.php'), null);

        $metricBag = (new MetricBag())
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 10, 'extra' => 'fopen'])
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 20, 'extra' => 'exec'])
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 30]); // no function name

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => $level === SymbolLevel::File ? [$fileInfo] : []);
        $repository->method('get')
            ->willReturn($metricBag);

        $channel = new \Qualimetrix\Analysis\Finding\Contract\Channel\FindingChannel(ErrorSuppressionRule::NAME);
        $publication = new \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelPublication(new \Qualimetrix\Analysis\Finding\Contract\RuleEnablement([
            new \Qualimetrix\Analysis\Finding\Contract\EnablementDecision(new \Qualimetrix\Analysis\Finding\Contract\Selection\SelectionCellAddress(ErrorSuppressionRule::NAME, $channel, SymbolLevel::File, \Qualimetrix\Analysis\Finding\Contract\Channel\ChannelSelectionRole::Selectable), new \Qualimetrix\Analysis\Finding\Contract\Selection\AuthoredCellDecision(\Qualimetrix\Analysis\Finding\Contract\Selection\CellSwitch::On, \Qualimetrix\Analysis\Finding\Contract\Selection\CellAdmission::Direct)),
        ], null));
        $session = new \Qualimetrix\Analysis\Finding\Population\PopulationSession(($publication)->publishes(...));
        $context = (new AnalysisContext($repository))->withPopulationTrace($session);
        $findings = $rule->analyze($context);
        self::assertSame(2, $session->freeze()->judgedCount());
        self::assertSame(1, $session->freeze()->unjudgedCount());
        self::assertSame('allowed-extra', $session->freeze()->abstentions()[0]->gate);
        self::assertSame('occurrence', $session->freeze()->abstentions()[0]->unit);

        // fopen is allowed, so only exec and the no-function entry should produce findings
        self::assertCount(2, $findings);
        self::assertSame(20, $findings[0]->location->line);
        self::assertSame(30, $findings[1]->location->line);
    }

    #[Test]
    public function itAllowsAnOperandWhoseEveryFunctionIsAllowedAndNamesThemAllOtherwise(): void
    {
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions(allowedFunctions: ['rmdir', 'unlink']));

        $symbolPath = SymbolPath::forFile(RelativePath::fromString('src/File.php'));
        $fileInfo = new SymbolInfo($symbolPath, RelativePath::fromString('src/File.php'), null);

        $metricBag = (new MetricBag())
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 10, 'extra' => 'rmdir,unlink'])
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 20, 'extra' => 'touch,unlink']);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => $level === SymbolLevel::File ? [$fileInfo] : []);
        $repository->method('get')
            ->willReturn($metricBag);

        $findings = $rule->analyze(new AnalysisContext($repository));

        self::assertCount(1, $findings);
        self::assertSame(20, $findings[0]->location->line);
        self::assertSame('Error suppression (@) on touch(), unlink() - handle errors explicitly', $findings[0]->message);
    }

    #[Test]
    public function itFallsBackToTheBaseMessageWhenNoFunctionNameIsKnown(): void
    {
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions());

        $symbolPath = SymbolPath::forFile(RelativePath::fromString('src/File.php'));
        $fileInfo = new SymbolInfo($symbolPath, RelativePath::fromString('src/File.php'), null);

        $metricBag = (new MetricBag())
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 10, 'extra' => '']);

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => $level === SymbolLevel::File ? [$fileInfo] : []);
        $repository->method('get')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
        self::assertSame(
            'Error suppression operator (@) detected - handle errors explicitly',
            $findings[0]->message,
        );
    }

    #[Test]
    public function itNeverFiltersASuppressionWithoutAKnownFunctionName(): void
    {
        // @$obj->method() has no function name (extra is null) — always reported
        $rule = new ErrorSuppressionRule(new ErrorSuppressionOptions(
            allowedFunctions: ['fopen'],
        ));

        $symbolPath = SymbolPath::forFile(RelativePath::fromString('src/File.php'));
        $fileInfo = new SymbolInfo($symbolPath, RelativePath::fromString('src/File.php'), null);

        $metricBag = (new MetricBag())
            ->withEntry('codeSmell.error_suppression', ['subjectKind' => 'file', 'line' => 5]); // no extra = method call or other

        $repository = self::createStub(MetricRepositoryInterface::class);
        $repository->method('all')
            ->willReturnCallback(fn(SymbolLevel $level) => $level === SymbolLevel::File ? [$fileInfo] : []);
        $repository->method('get')
            ->willReturn($metricBag);

        $context = new AnalysisContext($repository);
        $findings = $rule->analyze($context);

        self::assertCount(1, $findings);
    }

}
