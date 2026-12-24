<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit\UnusedPrivate;

use Generator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\ReadTraits;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateCompositionCollector;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateFacts;
use Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Support\UnusedPrivate\UnusedPrivateMeasurement;

#[CoversClass(UnusedPrivateCompositionCollector::class)]
#[CoversClass(ReadTraits::class)]
#[CoversClass(UnusedPrivateFacts::class)]
final class UnusedPrivateCompositionTest extends TestCase
{
    private const string REPORT = <<<'PHP'
<?php
namespace App;
final class Report {
    use Helps;
    private string $note = '';
    private const LIMIT = 1;
    private function clock(): string { return 'now'; }
    private function dead(): bool { return true; }
}
PHP;

    /** @return Generator<string, array{array<string, string>, list<string>}> files beside Report, unused members left */
    public static function provideTraits(): Generator
    {
        $all = ['clock', 'dead', 'note', 'LIMIT'];
        yield 'an abstract method the trait calls' => [
            ['Helps.php' => 'trait Helps { abstract private function clock(): string; public function now() { return $this->clock(); } }'],
            ['dead', 'note', 'LIMIT'],
        ];
        yield 'an abstract method nobody calls is still required' => [
            ['Helps.php' => 'trait Helps { abstract private function CLOCK(): string; }'],
            ['dead', 'note', 'LIMIT'],
        ];
        yield 'an own body the class overrides' => [
            ['Helps.php' => 'trait Helps { private function clock(): string { return ""; } public function now() { return $this->Clock(); } }'],
            ['dead', 'note', 'LIMIT'],
        ];
        yield 'a property and a constant' => [
            ['Helps.php' => 'trait Helps { public function now() { return $this->note . self::LIMIT; } }'],
            ['clock', 'dead'],
        ];
        yield 'a property hook' => [
            ['Helps.php' => 'trait Helps { public string $now { get => $this->clock(); } }'],
            ['dead', 'note', 'LIMIT'],
        ];
        yield 'the values of a property and a constant' => [
            ['Helps.php' => 'trait Helps { private array $map = [self::LIMIT => 1]; }'],
            ['clock', 'dead', 'note'],
        ];
        yield 'either of two declarations in one file' => [
            ['Helps.php' => 'if (PHP_VERSION_ID > 1) { trait Helps { public function now() { return $this->clock(); } } } else { trait Helps { } }'],
            ['dead', 'note', 'LIMIT'],
        ];
        yield 'a member name in another case is another property or constant' => [
            ['Helps.php' => 'trait Helps { public function now() { return $this->Note . self::limit; } }'],
            $all,
        ];
        yield 'a magic method' => [
            ['Helps.php' => 'trait Helps { public function __call($name, $arguments) {} }'],
            ['note', 'LIMIT'],
        ];
        yield 'a trait of the trait' => [
            ['Helps.php' => 'trait Helps { use Inner; }', 'Inner.php' => 'trait Inner { use Helps; public function now() { return $this->clock(); } }'],
            ['dead', 'note', 'LIMIT'],
        ];
        yield 'any of two declarations sharing the name' => [
            ['Helps.php' => 'trait Helps {}', 'Other.php' => 'trait helps { public function now() { return $this->clock(); } }'],
            ['dead', 'note', 'LIMIT'],
        ];
        yield 'a trait that uses nothing' => [['Helps.php' => 'trait Helps {}'], $all];
    }

    /**
     * @param array<string, string> $files
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideTraits')]
    public function itJoinsTheUsesOfATraitFromAnotherFile(array $files, array $expected): void
    {
        $metrics = UnusedPrivateMeasurement::byName(['Report.php' => self::REPORT, ...array_map(static fn(string $code): string => "<?php\nnamespace App;\n" . $code, $files)]);

        $names = [];
        foreach (['method', 'property', 'constant'] as $kind) {
            array_push($names, ...array_column($metrics->entries("code-smell.unused-private.$kind:App\\Report"), 'name'));
        }
        self::assertSame($expected, $names);
        self::assertSame(\count($expected), $metrics->get('code-smell.unused-private.total:App\Report'));
    }

    #[Test]
    public function itDoesNotJudgeALeftoverMemberWhenATraitWasNotRead(): void
    {
        foreach ([[], ['Helps.php' => '<?php namespace App; trait Helps { use \Vendor\Unknown; }']] as $files) {
            $metrics = UnusedPrivateMeasurement::byName(['Report.php' => self::REPORT, ...$files]);

            self::assertNull($metrics->get('code-smell.unused-private.total:App\Report'));
            self::assertSame([], $metrics->entries('code-smell.unused-private.method:App\Report'));
        }
    }

    #[Test]
    public function itReadsBothDeclarationsOfATraitBesideItsClass(): void
    {
        $metrics = UnusedPrivateMeasurement::byName(['Own.php' => <<<'PHP'
<?php
if (PHP_VERSION_ID > 1) {
    trait Compat { function now() { return $this->first(); } }
} else {
    trait Compat { function now() { return $this->second(); } }
}
class Own { use Compat; private function first() {} private function second() {} private function dead() {} }
PHP]);

        self::assertSame(['dead'], array_column($metrics->entries('code-smell.unused-private.method:Own'), 'name'));
    }

    #[Test]
    public function itPublishesZeroWhenNoMemberIsLeftOverWhateverTheTraitDoes(): void
    {
        $metrics = UnusedPrivateMeasurement::byName(['Clean.php' => '<?php namespace App; class Clean { use \Vendor\Unknown; private $p; function m() { return $this->p; } }']);

        self::assertSame(0, $metrics->get('code-smell.unused-private.total:App\Clean'));
    }

    /** @return Generator<string, array{string}> */
    public static function provideOwnTypeReceivers(): Generator
    {
        yield 'instanceof self' => ['public static function best(self|Failure $r) { return $r instanceof self && $r->small(); }'];
        yield 'documented list<self>' => ['/** @param list<self> $all */ public static function any(array $all) { foreach ($all as $one) { if ($one->small()) { return true; } } }'];
        yield 'result of an own factory' => ['public static function of(): ?self { return null; } public static function run() { $own = self::of(); return $own?->small(); }'];
        yield 'branch that excludes the other type' => ['public static function run(callable $pass) { $r = $pass(); return $r instanceof Failure ? null : $r->small(); }'];
        yield 'own object in a property' => ['private ?self $next = null; public function run() { return $this->next->small(); }'];
        yield 'static call on an object' => ['public static function run(object $o) { return $o::small(); }'];
    }

    #[Test]
    #[DataProvider('provideOwnTypeReceivers')]
    public function itCountsAMethodCalledOnAValueThatMayBeAnOwnObject(string $body): void
    {
        $metrics = UnusedPrivateMeasurement::byName(['Own.php' => "<?php\nnamespace App;\nclass Own { $body private function small() { return true; } private function dead() {} }"]);

        self::assertSame(['dead'], array_column($metrics->entries('code-smell.unused-private.method:App\Own'), 'name'));
    }
}
