<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\NpathArithmetic;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementCatalog;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementDefinition;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

#[CoversClass(MeasurementCatalog::class)]
#[CoversClass(MeasurementDefinition::class)]
final class MeasurementCatalogTest extends TestCase
{
    private const string OWNER = 'declaration:class:App\Widget@Widget.php';
    private const array DECLARATION = ['declaration', 'measured', null, null];

    #[Test]
    #[TestWith(['configured', false])]
    #[TestWith(['configured', true])]
    #[TestWith(['builtin', false])]
    #[TestWith(['builtin', true])]
    public function itKeepsFormulaDefinitionsWithoutEvaluatingThemWhenNoFileSucceeded(string $origin, bool $value): void
    {
        $catalog = new MeasurementCatalog(static function (int $bytes): void {}, ['declarationLines' => [], 'measuredFiles' => []], []);
        $catalog->summary(['scope', 'covered']);
        $catalog->mode('full', null);
        $catalog->define(1, 'project', 'computed.cost', ['aggregate', $origin, 'namespace', '42']);
        if ($value) {
            $catalog->subject(1, 'project:', 'project', null, ['(project)', null, null, null, null, null, null, null, false]);
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage('Metric outside its declared scope.');
            $catalog->value(1, 42.0, 0);
        }
        $catalog->finish();
        $this->addToAssertionCount(1);
    }

    #[Test]
    #[TestWith(['group'])]
    #[TestWith(['sample'])]
    #[TestWith(['definition'])]
    public function itChecksHeadroomBeforeIndexingAbsences(string $step): void
    {
        $deny = new stdClass();
        $deny->step = 'group';
        $failure = new RuntimeException('Insufficient memory.');
        $catalog = new MeasurementCatalog(static function (int $bytes) use ($step, $deny, $failure): void {
            if ($deny->step === $step && $bytes > 0) {
                throw $failure;
            }
        }, ['declarationLines' => [], 'measuredFiles' => ['Widget.php' => true]], []);
        $catalog->summary(['scope', 'covered']);
        $this->expectExceptionObject($failure);
        $catalog->summary(['absence', 'class', 'computed.cost', 0, 1]);
        $deny->step = 'sample';
        $catalog->summary(['sample', self::OWNER]);
        $catalog->mode('full', null);
        $deny->step = 'definition';
        $catalog->define(3, 'class', 'computed.cost', ['declaration', 'configured', 'class', 'null']);
    }

    #[Test]
    #[TestWith(['duplicate', 'Duplicate computed absence.'])]
    #[TestWith(['incomplete', 'Incomplete computed absence.'])]
    #[TestWith(['late-key', 'Invalid computed absence key.'])]
    public function itClosesEachAbsenceGroupBeforeTheNextOne(string $fault, string $reason): void
    {
        $catalog = new MeasurementCatalog(static function (int $bytes): void {}, [
            'declarationLines' => [], 'measuredFiles' => [],
        ], []);
        $catalog->summary(['scope', 'covered']);
        $group = ['absence', 'class', 'computed.cost', 1, 0];
        $catalog->summary($group);
        $catalog->summary(['missing', 'a']);
        if ($fault !== 'incomplete') {
            $catalog->summary(['sample', self::OWNER]);
        }
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($reason);
        $catalog->summary(match ($fault) {
            'duplicate' => $group,
            'incomplete' => ['absence', 'class', 'computed.other', 0, 1],
            default => ['missing', 'b'],
        });
    }

    #[Test]
    public function itSkipsFormulaTotalsForDeclarationOnlyRuns(): void
    {
        $catalog = self::catalog('none', 'only architecture rules were selected');
        $catalog->define(1, 'class', 'computed.cost', ['declaration', 'configured', 'class', '42']);
        self::logicalSubject($catalog);
        self::classSubject($catalog, 2);
        self::fileSubject($catalog, 3);
        $catalog->finish();
        $this->addToAssertionCount(1);
    }

    #[Test]
    #[TestWith(['valid'])]
    #[TestWith(['measured'])]
    #[TestWith(['builtin'])]
    #[TestWith(['unknown'])]
    #[TestWith(['wrong-level'])]
    #[TestWith(['repeat-sample'])]
    #[TestWith(['missing-sample'])]
    #[TestWith(['missing-key'])]
    #[TestWith(['repeat-key'])]
    #[TestWith(['extra-key'])]
    #[TestWith(['valid-keys'])]
    #[TestWith(['too-many'])]
    #[TestWith(['unknown-subject'])]
    #[TestWith(['present'])]
    public function itChecksComputedAbsencesAgainstTheRecordedCatalogAndSubjects(string $case): void
    {
        $catalog = new MeasurementCatalog(static function (int $bytes): void {}, [
            'declarationLines' => [self::OWNER => 2], 'measuredFiles' => ['Widget.php' => true],
        ], [self::OWNER => 'App\Widget']);
        $catalog->summary(['scope', 'covered']);
        if (!str_starts_with($case, 'valid')) {
            $this->expectException(UnexpectedValueException::class);
            $this->expectExceptionMessage(match ($case) {
                'present' => 'Value contradicts computed absence.',
                'repeat-sample', 'too-many' => 'Invalid computed absence sample.',
                'missing-sample', 'missing-key' => 'Incomplete computed absence.',
                'repeat-key', 'extra-key' => 'Invalid computed absence key.',
                default => 'Unmatched computed absence.',
            });
        }
        $missing = \in_array($case, ['valid-keys', 'repeat-key', 'missing-key'], true);
        $group = ['absence', $case === 'wrong-level' ? 'file' : 'class', 'computed.cost', $missing ? 1 : 0, $missing ? 0 : ($case === 'repeat-sample' ? 2 : 1)];
        $catalog->summary($group);
        if (\in_array($case, ['valid-keys', 'extra-key', 'repeat-key'], true)) {
            $catalog->summary(['missing', 'a']);
            $catalog->summary(['missing', $case === 'repeat-key' ? 'a' : 'b']);
        }
        if ($case !== 'missing-sample') {
            $catalog->summary(['sample', $case === 'unknown-subject' ? 'other' : self::OWNER]);
        }
        if ($case === 'too-many' || $case === 'repeat-sample') {
            $catalog->summary(['sample', $case === 'too-many' ? 'other' : self::OWNER]);
        }
        $catalog->mode('full', null);
        if ($case !== 'unknown') {
            $metadata = $case === 'measured' ? self::DECLARATION : ['declaration', $case === 'builtin' ? 'builtin' : 'configured', 'class', '42'];
            $catalog->define(1, 'class', 'computed.cost', $metadata);
        }
        self::logicalSubject($catalog);
        self::classSubject($catalog, 2);
        if ($case === 'present') {
            $catalog->value(1, 42.0, 0);
        }
        self::fileSubject($catalog, 3);
        self::aggregates($catalog, 4);
        $catalog->finish();
        $this->addToAssertionCount(1);
    }

    #[Test]
    #[TestWith([0, 1, 0, 1])]
    #[TestWith([2, 2, 1, NpathArithmetic::LIMIT])]
    #[TestWith([null, null, 1, NpathArithmetic::LIMIT - 1])]
    #[TestWith([null, null, null, 1])]
    public function itAcceptsOnlyLocalDepthEvidenceAndTheProducerSaturationBoundary(?int $depth, ?int $quality, ?int $flag, int $paths): void
    {
        $catalog = self::atClass();
        if ($depth !== null && $quality !== null) {
            $catalog->value(1, $depth, $quality);
        }
        if ($flag !== null) {
            $catalog->value(2, $flag, 0);
        }
        $catalog->value(4, 2, 0);
        self::methodSubject($catalog);
        $catalog->value(3, $paths, $paths === NpathArithmetic::LIMIT ? 3 : 1);
        self::fileSubject($catalog);
        self::aggregates($catalog, 5);
        $catalog->value(5, 42, 0);
        $catalog->finish();
        $this->addToAssertionCount(1);
    }

    #[Test]
    #[TestWith([1, 1, 1])]
    #[TestWith([1, 2, 0])]
    #[TestWith([2, 0, 1])]
    #[TestWith([2, 0, 0])]
    #[TestWith([2, 1, null])]
    #[TestWith([2, 2, null])]
    #[TestWith([null, null, 0])]
    #[TestWith([1.0, 1, 0])]
    #[TestWith([-1, 1, 0])]
    #[TestWith([0, 2, 1])]
    #[TestWith([2, 1, 0.0])]
    #[TestWith([null, null, 2])]
    #[TestWith([null, null, -1])]
    public function itRejectsContradictoryDepthBeforeChangingSubject(int|float|null $depth, ?int $quality, int|float|null $flag): void
    {
        $catalog = self::atClass();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid measurement quality.');
        if ($depth !== null && $quality !== null) {
            $catalog->value(1, $depth, $quality);
        }
        if ($flag !== null) {
            $catalog->value(2, $flag, 0);
        }
        self::methodSubject($catalog);
    }

    #[Test]
    public function itChecksTheLastDepthEvenWhenTheFlagPrecedesIt(): void
    {
        $catalog = self::catalog();
        $catalog->define(1, 'class', 'design.dit-unresolved', self::DECLARATION);
        $catalog->define(2, 'class', 'design.dit', self::DECLARATION);
        self::logicalSubject($catalog);
        self::fileSubject($catalog, 2);
        self::classSubject($catalog, 3);
        $catalog->value(1, 1, 0);
        $catalog->value(2, 2, 1);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid measurement quality.');
        $catalog->finish();
    }

    #[Test]
    #[TestWith([NpathArithmetic::LIMIT, 1])]
    #[TestWith([NpathArithmetic::LIMIT + 1, 1])]
    #[TestWith([NpathArithmetic::LIMIT + 1, 3])]
    #[TestWith([NpathArithmetic::LIMIT - 1, 3])]
    #[TestWith([NpathArithmetic::LIMIT * 1.0, 3])]
    #[TestWith([1.0, 1])]
    #[TestWith([0, 1])]
    #[TestWith([-1, 1])]
    #[TestWith([1, 0])]
    #[TestWith([1, 2])]
    public function itRejectsInvalidCallablePaths(int|float $value, int $quality): void
    {
        $catalog = self::atClass();
        self::methodSubject($catalog);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid measurement quality.');
        $catalog->value(3, $value, $quality);
    }

    #[Test]
    #[TestWith([2, 1])]
    #[TestWith([4, 2])]
    public function itRejectsQualityOnUnqualifiedKeys(int $definition, int $quality): void
    {
        $catalog = self::atClass();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid measurement quality.');
        $catalog->value($definition, 1, $quality);
    }

    #[Test]
    #[TestWith(['full', null, 3])]
    #[TestWith(['full', null, 99])]
    #[TestWith(['none', 'only architecture rules were selected', 4])]
    public function itRejectsValuesOutsideTheDeclaredScopeOrMode(string $mode, ?string $reason, int $definition): void
    {
        $catalog = self::atClass($mode, $reason);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Metric outside its declared scope.');
        $catalog->value($definition, 1, 0);
    }

    #[Test]
    #[TestWith(['none', null])]
    #[TestWith(['full', 'unexpected'])]
    #[TestWith(['partial', null])]
    public function itRejectsInvalidModeAndReason(string $mode, ?string $reason): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid measurement mode.');
        self::catalog($mode, $reason);
    }

    /** @param list<mixed> $metadata */
    #[Test]
    #[TestWith(['unknown', 'cost', self::DECLARATION])]
    #[TestWith(['file', 'computed.cost', ['aggregate', 'configured', 'file', '42']])]
    #[TestWith(['callable', 'computed.cost', ['declaration', 'builtin', 'callable', '42']])]
    #[TestWith(['class', '', self::DECLARATION])]
    #[TestWith(['class', 'internal:key', self::DECLARATION])]
    #[TestWith(['class', 'cost', ['declaration', 'measured', null]])]
    #[TestWith(['class', 'cost', ['declaration', 'measured', 'cost', null]])]
    #[TestWith(['class', 'cost', ['declaration', 'unknown', 'class', '42']])]
    #[TestWith(['class', 'cost.avg', ['declaration', 'aggregation', 'cost', 'max']])]
    #[TestWith(['class', 'computed.cost', ['declaration', 'configured', 'namespace', '42']])]
    #[TestWith(['project', 'health.cost', ['aggregate', 'builtin', 'class', '42']])]
    #[TestWith(['class', 'computed.cost', ['declaration', 'configured', 'class', '']])]
    #[TestWith(['class', 'design.dit', ['declaration', 'configured', 'class', '42']])]
    #[TestWith(['class', 'complexity.npath', self::DECLARATION])]
    #[TestWith(['class', 'design.dit-unresolved', ['logical', 'measured', null, null]])]
    public function itRejectsInvalidDefinitions(string $level, string $key, array $metadata): void
    {
        $catalog = self::catalog();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid metric definition.');
        $catalog->define(1, $level, $key, $metadata);
    }

    #[Test]
    #[TestWith(['file', 'logical', 'measured', null, null])]
    #[TestWith(['class', 'aggregate', 'measured', null, null])]
    #[TestWith(['class', 'logical', 'configured', 'class', '42'])]
    public function itRejectsImpossibleStorage(string $level, string $scope, string $origin, ?string $source, ?string $detail): void
    {
        $catalog = self::catalog();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid metric scope.');
        $catalog->define(1, $level, 'computed.cost', [$scope, $origin, $source, $detail]);
    }

    private static function catalog(string $mode = 'full', ?string $reason = null): MeasurementCatalog
    {
        $catalog = new MeasurementCatalog(static function (int $bytes): void {}, [
            'declarationLines' => [self::OWNER => 2], 'analyzedFiles' => ['Widget.php'], 'inspectionFailures' => [],
            'measuredFiles' => ['Widget.php' => true],
        ], [self::OWNER => 'App\Widget']);
        $catalog->summary(['scope', 'covered']);
        $catalog->mode($mode, $reason);

        return $catalog;
    }

    private static function atClass(string $mode = 'full', ?string $reason = null): MeasurementCatalog
    {
        $catalog = self::catalog($mode, $reason);
        $catalog->define(1, 'class', 'design.dit', self::DECLARATION);
        $catalog->define(2, 'class', 'design.dit-unresolved', self::DECLARATION);
        $catalog->define(3, 'callable', 'complexity.npath', self::DECLARATION);
        $catalog->define(4, 'class', 'complexity.wmc', self::DECLARATION);
        $catalog->define(5, 'project', 'computed.cost', ['aggregate', 'configured', 'namespace', '42']);
        $catalog->define(6, 'class', 'complexity.npath.max', ['declaration', 'aggregation', 'complexity.npath', 'max']);
        $catalog->define(7, 'namespace', 'health.overall', ['aggregate', 'builtin', 'namespace', '42']);
        self::logicalSubject($catalog);
        self::classSubject($catalog, 2);

        return $catalog;
    }

    private static function logicalSubject(MeasurementCatalog $catalog): void
    {
        $catalog->subject(1, 'class:App\Widget', 'logical', null, ['App', 'Widget', null, null, null, null, null, null, false]);
    }

    private static function classSubject(MeasurementCatalog $catalog, int $id): void
    {
        $catalog->subject($id, self::OWNER, 'class', 1, ['App', 'Widget', null, 'Widget.php', 2, 0, null, null, false]);
    }

    private static function methodSubject(MeasurementCatalog $catalog): void
    {
        $catalog->subject(3, 'declaration:callable:App\Widget::run@Widget.php', 'method', null, ['App', 'Widget', 'run', 'Widget.php', 3, 0, 'method', self::OWNER, false]);
    }

    private static function fileSubject(MeasurementCatalog $catalog, int $id = 4): void
    {
        $catalog->subject($id, 'file:Widget.php', 'file', null, [null, null, null, 'Widget.php', null, null, null, null, false]);
    }

    private static function aggregates(MeasurementCatalog $catalog, int $id): void
    {
        $catalog->subject($id, 'ns:App', 'namespace', null, ['App', null, null, null, null, null, null, null, false]);
        $catalog->subject($id + 1, 'project:', 'project', null, ['(project)', null, null, null, null, null, null, null, false]);
    }
}
