<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Snapshot\Unit;

use Closure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementAggregates;
use Qualimetrix\Analysis\Snapshot\Format\Measurement\MeasurementCatalog;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\MetricSubjectCodec;
use Qualimetrix\Core\Symbol\SymbolPath;
use RuntimeException;
use UnexpectedValueException;

#[CoversClass(MeasurementCatalog::class)]
#[CoversClass(MeasurementAggregates::class)]
final class MeasurementPopulationTest extends TestCase
{
    private const string OWNER = 'declaration:class:App\Sub\Leaf\Widget@a.php';

    /** @param list<string> $namespaces */
    #[Test]
    #[TestWith(['', ['']])]
    #[TestWith(['App\Sub', ['App', 'APP\Sub']])]
    #[TestWith([null, ['']])]
    #[TestWith([null, ['Named']])]
    #[TestWith([null, ['Empty', 'Empty\Nested']])]
    #[TestWith(['app\sub\leaf', ['APP', 'App\Sub', 'APP\Sub\Leaf', 'Other'], true])]
    #[TestWith(['APP', ['App\Sub\Leaf', 'App\Sub', 'App'], true])]
    public function itAcceptsTheMinimumAndAdditionalSourceNamespaces(?string $function, array $namespaces, bool $class = false): void
    {
        self::verify($function, $namespaces, $class);
        $this->addToAssertionCount(1);
    }

    /** @param list<string> $namespaces */
    #[Test]
    #[TestWith([null, [], false, true, 'Missing measured namespace population.'])]
    #[TestWith([null, ['Named'], false, false, 'Expected one measured project.'])]
    #[TestWith([null, ['Named', 'NAMED'], false, true, 'Duplicate measured namespace.'])]
    #[TestWith([null, ['App', 'App\Sub'], true, true, 'Incomplete measured namespace set.'])]
    #[TestWith([null, ['App', 'App\Sub\Leaf'], true, true, 'Incomplete measured namespace set.'])]
    #[TestWith([null, ['App\Sub', 'App\Sub\Leaf'], true, true, 'Incomplete measured namespace set.'])]
    #[TestWith(['', ['App'], false, true, 'Incomplete measured namespace set.'])]
    #[TestWith(['App\Sub', ['App'], false, true, 'Incomplete measured namespace set.'])]
    #[TestWith(['App\Sub', ['App\Sub'], false, true, 'Incomplete measured namespace set.'])]
    #[TestWith(['Other', ['App', 'App\Sub', 'App\Sub\Leaf'], true, true, 'Incomplete measured namespace set.'])]
    public function itRejectsConsistentRemovalOfSubjectsAndTheirFormulaValuesAfterLateFailure(
        ?string $function,
        array $namespaces,
        bool $class,
        bool $project,
        string $reason,
    ): void {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage($reason);
        self::verify($function, $namespaces, $class, $project);
    }

    #[Test]
    #[TestWith(['project:', 'project', '(project)'])]
    #[TestWith(['ns:', 'namespace', ''])]
    public function itRejectsAnEmptyBagWithoutSuccessfulCollection(string $canonical, string $kind, string $namespace): void
    {
        $catalog = new MeasurementCatalog(static function (int $bytes): void {}, [
            'declarationLines' => [], 'measuredFiles' => [], 'inspectionFailures' => ['a.php'],
        ], []);
        $catalog->summary(['scope', 'covered']);
        $catalog->mode('full', null);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Unexpected metric subject without measured files.');
        $catalog->subject(1, $canonical, $kind, null, [$namespace, null, null, null, null, null, null, null, false]);
        $catalog->finish();
    }

    #[Test]
    public function itRequiresTheNamespaceOfAMethodWithoutANamedOwner(): void
    {
        $catalog = new MeasurementCatalog(static function (int $bytes): void {}, [
            'declarationLines' => [], 'measuredFiles' => ['a.php' => true],
        ], []);
        $catalog->summary(['scope', 'covered']);
        $catalog->mode('full', null);
        $catalog->subject(1, 'declaration:callable:App\{anonymous#0}::go@a.php', 'method', null, [
            'App', '{anonymous#0}', 'go', 'a.php', 2, 0, 'method', null, true,
        ]);
        $catalog->subject(2, 'file:a.php', 'file', null, [null, null, null, 'a.php', null, null, null, null, false]);
        $catalog->subject(3, 'ns:', 'namespace', null, ['', null, null, null, null, null, null, null, false]);
        $catalog->subject(4, 'project:', 'project', null, ['(project)', null, null, null, null, null, null, null, false]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Incomplete measured namespace set.');
        $catalog->finish();
    }

    #[Test]
    public function itStopsAtTheFirstMissingParentOfADeepName(): void
    {
        $name = str_repeat('A\\', 5000) . 'B';
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Incomplete measured namespace set.');
        self::verify($name, [$name]);
    }

    #[Test]
    public function itChecksHeadroomBeforeIndexingALongCallableNamespace(): void
    {
        $failure = new RuntimeException('No headroom.');
        $this->expectExceptionObject($failure);
        self::verify(str_repeat('A', 4096), [], checkpoint: static function (int $bytes) use ($failure): void {
            if ($bytes >= 4096) {
                throw $failure;
            }
        });
    }

    /**
     * @param list<string> $namespaces
     * @param (Closure(int):void)|null $checkpoint
     */
    private static function verify(?string $function, array $namespaces, bool $class = false, bool $project = true, ?Closure $checkpoint = null): void
    {
        $catalog = new MeasurementCatalog($checkpoint ?? static function (int $bytes): void {}, [
            'measuredFiles' => ['a.php' => true], 'analyzedFiles' => [], 'inspectionFailures' => ['a.php'],
            'declarationLines' => $class ? [self::OWNER => 1] : [],
        ], $class ? [self::OWNER => 'App\Sub\Leaf\Widget'] : []);
        $catalog->summary(['scope', 'covered']);
        $catalog->mode('full', null);
        $catalog->define(1, 'namespace', 'computed.cost', ['aggregate', 'configured', 'namespace', '42']);
        $catalog->define(2, 'project', 'computed.cost', ['aggregate', 'configured', 'namespace', '42']);
        $id = 0;
        if ($class) {
            $catalog->subject(++$id, 'class:App\Sub\Leaf\Widget', 'logical', null, ['App\Sub\Leaf', 'Widget', null, null, null, null, null, null, false]);
            $catalog->subject(++$id, self::OWNER, 'class', 1, ['App\Sub\Leaf', 'Widget', null, 'a.php', 1, 0, null, null, false]);
        }
        if ($function !== null) {
            $subject = MetricSubjectCodec::decode(MetricSubjectCodec::encodeFunction($function, 'go'), RelativePath::fromString('a.php'));
            $catalog->subject(++$id, $subject->toCanonical(), 'function', null, [$function, null, 'go', 'a.php', 2, 0, 'function', null, false]);
        }
        $catalog->subject(++$id, 'file:a.php', 'file', null, [null, null, null, 'a.php', null, null, null, null, false]);
        foreach ($namespaces as $name) {
            $catalog->subject(++$id, SymbolPath::forNamespace($name)->toCanonical(), 'namespace', null, [$name, null, null, null, null, null, null, null, false]);
            $catalog->value(1, 42, 0);
        }
        if ($project) {
            $catalog->subject(++$id, 'project:', 'project', null, ['(project)', null, null, null, null, null, null, null, false]);
            $catalog->value(2, 42, 0);
        }
        $catalog->finish();
    }
}
