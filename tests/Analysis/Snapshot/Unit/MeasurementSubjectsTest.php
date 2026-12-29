<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementCallables;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementSubjects;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\MetricSubjectCodec;
use Qualimetrix\Core\Symbol\SymbolPath;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

#[CoversClass(MeasurementSubjects::class)]
#[CoversClass(MeasurementCallables::class)]
final class MeasurementSubjectsTest extends TestCase
{
    private const string FIRST = 'declaration:class:One@a.php';
    private const string SECOND = self::FIRST . '#1';
    private const string OTHER_FILE = 'declaration:class:One@b.php';
    private const string OTHER_CLASS = 'declaration:class:Two@a.php';
    private const string ALIAS = 'declaration:class:one@a.php';

    /** @param (Closure(int):void)|null $checkpoint */
    private static function subjects(?Closure $checkpoint = null): MeasurementSubjects
    {
        $names = [
            self::FIRST => 'One', self::SECOND => 'One', self::OTHER_FILE => 'One',
            self::OTHER_CLASS => 'Two', self::ALIAS => 'One',
        ];

        return new MeasurementSubjects($checkpoint ?? static function (int $bytes): void {}, [
            'analyzedFiles' => ['a.php'],
            'inspectionFailures' => ['b.php', 'parse.php'],
            'measuredFiles' => ['a.php' => true, 'b.php' => true],
            'declarationLines' => array_fill_keys(array_keys($names), 1),
        ], $names);
    }

    private static function classes(): MeasurementSubjects
    {
        $subjects = self::subjects();
        $subjects->accept(1, 'class:One', 'logical', null, ['', 'One', null, null, null, null, null, null, false]);
        $subjects->accept(2, 'class:Two', 'logical', null, ['', 'Two', null, null, null, null, null, null, false]);
        $subjects->accept(3, self::FIRST, 'class', 1, ['', 'One', null, 'a.php', 1, 0, null, null, false]);
        $subjects->accept(4, self::SECOND, 'class', 1, ['', 'One', null, 'a.php', 1, 1, null, null, false]);
        $subjects->accept(5, self::OTHER_FILE, 'class', 1, ['', 'One', null, 'b.php', 1, 0, null, null, false]);
        $subjects->accept(6, self::OTHER_CLASS, 'class', 2, ['', 'Two', null, 'a.php', 1, 0, null, null, false]);
        $subjects->accept(7, self::ALIAS, 'class', 1, ['', 'one', null, 'a.php', 1, 0, null, null, false]);

        return $subjects;
    }

    private static function file(MeasurementSubjects $subjects, int $id, string $file): void
    {
        $subjects->accept($id, 'file:' . $file, 'file', null, [null, null, null, $file, 1, null, null, null, false]);
    }

    #[Test]
    #[TestWith([self::OTHER_CLASS, 'method', 'go'])]
    #[TestWith([self::OTHER_FILE, 'method', 'go'])]
    #[TestWith([self::ALIAS, 'method', 'go'])]
    #[TestWith([self::OTHER_FILE, 'property-hook', 'x::get'])]
    #[TestWith([null, 'method', 'go'])]
    public function itRequiresAnExactOwnerInTheSameFile(?string $owner, string $context, string $member): void
    {
        $subjects = self::classes();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid aggregation owner.');
        $subjects->accept(8, "declaration:callable:One::$member@a.php", 'method', null, ['', 'One', $member, 'a.php', 2, 0, $context, $owner, false]);
    }

    #[Test]
    #[TestWith(['function', null])]
    #[TestWith(['anonymous-callable', null])]
    #[TestWith(['property-hook', self::FIRST])]
    public function itRejectsAnInconsistentMethodKind(string $context, ?string $owner): void
    {
        $subjects = self::classes();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid callable context.');
        $subjects->accept(8, 'declaration:callable:One::go@a.php', 'method', null, ['', 'One', 'go', 'a.php', 2, 0, $context, $owner, false]);
    }

    #[Test]
    #[TestWith(['method', self::FIRST])]
    #[TestWith(['property-hook', self::FIRST])]
    #[TestWith(['anonymous-callable', null])]
    public function itRejectsAnInconsistentFunctionKind(string $context, ?string $owner): void
    {
        $subjects = self::classes();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid callable context.');
        $subjects->accept(8, 'declaration:func::go@a.php', 'function', null, ['', null, 'go', 'a.php', 2, 0, $context, $owner, false]);
    }

    #[Test]
    public function itRejectsAnOwnerInAnonymousContext(): void
    {
        $subjects = self::classes();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid aggregation owner.');
        $subjects->accept(8, 'declaration:callable:One::go@a.php', 'method', null, ['', 'One', 'go', 'a.php', 2, 0, 'method', self::FIRST, true]);
    }

    #[Test]
    public function itKeepsIndependentOrdinalsHooksNestedFunctionsAndAnonymousLineageWithoutAProject(): void
    {
        $subjects = self::classes();
        $subjects->accept(8, 'declaration:callable:One::go@a.php', 'method', null, ['', 'One', 'go', 'a.php', 2, 0, 'method', self::SECOND, false]);
        $subjects->accept(9, 'declaration:callable:One::x::get@a.php', 'method', null, ['', 'One', 'x::get', 'a.php', 2, 0, 'property-hook', self::FIRST, false]);
        $subjects->accept(10, 'declaration:callable:Two::go@a.php', 'method', null, ['', 'Two', 'go', 'a.php', 2, 0, 'method', null, true]);
        $subjects->accept(11, 'declaration:callable:{anonymous#0}::go@a.php', 'method', null, ['', '{anonymous#0}', 'go', 'a.php', 2, 0, 'method', null, true]);
        foreach (['One::go::{closure#1}', '{anonymous#0}::go::{closure#1}::{closure#1}', "f\xff"] as $i => $member) {
            $function = MetricSubjectCodec::decode(MetricSubjectCodec::encodeFunction('', $member), RelativePath::fromString('a.php'));
            $subjects->accept(12 + $i, $function->toCanonical(), 'function', null, [
                '', null, $member, 'a.php', 2, 0, $i === 2 ? 'function' : 'anonymous-callable', null, $i !== 0,
            ]);
        }
        self::file($subjects, 15, 'a.php');
        self::file($subjects, 16, 'b.php');
        $subjects->finish();
        $this->addToAssertionCount(1);
    }

    #[Test]
    #[TestWith(['a.php'])]
    #[TestWith(['b.php'])]
    public function itRequiresEverySuccessfulFileEvenAfterFailedInspection(string $present): void
    {
        $subjects = self::classes();
        self::file($subjects, 8, $present);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Incomplete measured file set.');
        $subjects->finish();
    }

    #[Test]
    public function itRefusesAParseFailureEvenWhenInspectionAlsoFailed(): void
    {
        $subjects = self::classes();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Unmeasured source');
        self::file($subjects, 8, 'parse.php');
    }

    #[Test]
    public function itRejectsExtraLogicalClasses(): void
    {
        $subjects = self::classes();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Unlinked logical class overlay.');
        $subjects->accept(8, 'class:Extra', 'logical', null, ['', 'Extra', null, null, null, null, null, null, false]);
        self::file($subjects, 9, 'a.php');
        self::file($subjects, 10, 'b.php');
        $subjects->finish();
    }

    #[Test]
    public function itRequiresTheRecordedLogicalSpelling(): void
    {
        $subjects = self::subjects();
        $subjects->accept(1, 'class:one', 'logical', null, ['', 'one', null, null, null, null, null, null, false]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Wrong logical class overlay.');
        $subjects->accept(2, self::ALIAS, 'class', 1, ['', 'one', null, 'a.php', 1, 0, null, null, false]);
    }

    #[Test]
    public function itPreservesRawOwnerAndFileBytes(): void
    {
        $file = RelativePath::fromString("a#3\xff.php");
        $class = "C\xfe";
        $path = SymbolPath::forClass('App', $class);
        $owner = MetricSubjectCodec::decode(MetricSubjectCodec::encodeClass('App', $class), $file)->toCanonical();
        $method = MetricSubjectCodec::decode(MetricSubjectCodec::encodeMethod('App', $class, 'go'), $file)->toCanonical();
        $subjects = new MeasurementSubjects(static function (int $bytes): void {}, [
            'measuredFiles' => [$file->value() => true],
            'declarationLines' => [$owner => 1],
        ], [$owner => $path->toString()]);
        $subjects->accept(1, $path->toCanonical(), 'logical', null, ['App', $class, null, null, null, null, null, null, false]);
        $subjects->accept(2, $owner, 'class', 1, ['App', $class, null, $file->value(), 1, 0, null, null, false]);
        $subjects->accept(3, $method, 'method', null, ['App', $class, 'go', $file->value(), 2, 0, 'method', $owner, false]);
        $subjects->accept(4, SymbolPath::forFile($file)->toCanonical(), 'file', null, [null, null, null, $file->value(), 1, null, null, null, false]);
        $subjects->finish();
        $this->addToAssertionCount(1);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function itChecksMemoryBeforeGrowingTheDeclarationOrFileIndex(bool $file): void
    {
        $deny = new stdClass();
        $deny->active = false;
        $failure = new RuntimeException('No headroom.');
        $subjects = self::subjects(static function (int $bytes) use ($deny, $failure): void {
            if ($deny->active && $bytes > 0) {
                throw $failure;
            }
        });
        $subjects->accept(1, 'class:One', 'logical', null, ['', 'One', null, null, null, null, null, null, false]);
        $subjects->accept(2, self::FIRST, 'class', 1, ['', 'One', null, 'a.php', 1, 0, null, null, false]);
        $deny->active = true;
        $this->expectExceptionObject($failure);
        if ($file) {
            self::file($subjects, 3, 'a.php');
        } else {
            $subjects->accept(3, self::SECOND, 'class', 1, ['', 'One', null, 'a.php', 1, 1, null, null, false]);
        }
    }

    #[Test]
    #[TestWith(['file:b.php', null, 'Inconsistent metric identity.'])]
    #[TestWith(['file:a.php', 'foreign', 'Inconsistent identity components.'])]
    public function itChecksCanonicalIdentityAndComponents(string $canonical, ?string $member, string $reason): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($reason);
        self::subjects()->accept(1, $canonical, 'file', null, [null, null, $member, 'a.php', 1, null, null, null, false]);
    }

    #[Test]
    public function itRefusesARepeatedDeclaration(): void
    {
        $subjects = self::classes();
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Duplicate measured declaration.');
        $subjects->accept(8, self::FIRST, 'class', 1, ['', 'One', null, 'a.php', 1, 0, null, null, false]);
    }

    #[Test]
    public function itRefusesARepeatedFile(): void
    {
        $subjects = self::classes();
        self::file($subjects, 8, 'a.php');
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Duplicate measured file.');
        self::file($subjects, 9, 'a.php');
    }

    #[Test]
    public function itRequiresAllDeclarations(): void
    {
        $subjects = self::subjects();
        self::file($subjects, 1, 'a.php');
        self::file($subjects, 2, 'b.php');
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Incomplete measured declaration set.');
        $subjects->finish();
    }
}
