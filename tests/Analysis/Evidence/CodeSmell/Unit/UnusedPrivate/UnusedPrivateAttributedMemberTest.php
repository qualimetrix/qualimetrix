<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Unit\UnusedPrivate;

use Generator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\ForeignAttribute;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateVisitor;
use Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Support\UnusedPrivate\UnusedPrivateMeasurement;

#[CoversClass(ForeignAttribute::class)]
#[CoversClass(UnusedPrivateVisitor::class)]
final class UnusedPrivateAttributedMemberTest extends TestCase
{
    #[Test]
    public function itReportsOnlyTheUnmappedPropertyOfAnEntity(): void
    {
        self::assertSame(['plain'], self::unusedOfOwn(<<<'PHP'
            namespace App;
            use Doctrine\ORM\Mapping as ORM;
            #[ORM\Entity]
            final class Own
            {
                #[ORM\Id, ORM\Column]
                private int $id;
                #[ORM\Version, ORM\Column(type: 'integer')]
                private int $version = 1;
                private int $plain = 1;

                public function __construct(#[ORM\Column] private string $name) {}
            }
            PHP));
    }

    /** @return Generator<string, array{string}> members nothing in the class uses */
    public static function provideMembersReadFromOutside(): Generator
    {
        yield 'property' => ['#[Mapped] private $member;'];
        yield 'static property' => ['#[Mapped] private static $member;'];
        yield 'every property of one declaration' => ['#[Mapped] private $member, $second;'];
        yield 'constant' => ['#[Mapped] private const MEMBER = 1;'];
        yield 'method' => ['#[Mapped] private function member() {}'];
        yield 'static method' => ['#[Mapped] private static function member() {}'];
        yield 'promoted property' => ['public function __construct(#[Mapped] private $member) {}'];
        yield 'own attribute beside a PHP attribute in one group' => ['#[\Deprecated, Mapped] private const MEMBER = 1;'];
        yield 'own attribute beside a PHP attribute in another group' => ['public function __construct(#[\SensitiveParameter] #[Mapped] private $member) {}'];
        yield 'imported name' => ['#[Handler] private function member() {}'];
        yield 'fully qualified name' => ['#[\Vendor\Handler] private function member() {}'];
        yield 'relative name' => ['#[namespace\Mapped] private $member;'];
        yield 'a namespaced class with the short name of a PHP attribute' => ['#[Deprecated] private const MEMBER = 1;'];
        yield 'an import that takes the short name of a PHP attribute' => ['#[Override] private function member() {}'];
    }

    #[Test]
    #[DataProvider('provideMembersReadFromOutside')]
    public function itDoesNotReportAMemberMarkedWithAForeignAttribute(string $member): void
    {
        self::assertSame([], self::unusedOfOwn(self::classWith($member)));
    }

    /** @return Generator<string, array{string}> */
    public static function provideMembersOnlyPhpReads(): Generator
    {
        yield 'promoted property' => ['public function __construct(#[\SensitiveParameter] private $member) {}'];
        yield 'method' => ['#[\NoDiscard] private function member() {}'];
        yield 'two PHP attributes' => ['#[\Deprecated] #[\NoDiscard] private function member() {}'];
        yield 'imported under another name' => ['public function __construct(#[Hidden] private $member) {}'];
        yield 'another letter case' => ['public function __construct(#[\sensitiveparameter] private $member) {}'];
    }

    #[Test]
    #[DataProvider('provideMembersOnlyPhpReads')]
    public function itStillReportsAMemberMarkedOnlyForPhp(string $member): void
    {
        self::assertSame(['member'], self::unusedOfOwn(self::classWith($member)));
    }

    #[Test]
    public function itReadsAnUnqualifiedPhpAttributeInTheGlobalNamespace(): void
    {
        self::assertSame(['member'], self::unusedOfOwn('class Own { public function __construct(#[SensitiveParameter] private $member) {} }'));
    }

    #[Test]
    public function itJudgesTheMembersOfAMarkedClassAndTheNeighboursOfAMarkedMember(): void
    {
        self::assertSame(
            ['neighbour'],
            self::unusedOfOwn('namespace App; #[Mapped] class Own { #[Mapped] private $member; private $neighbour; }'),
        );
    }

    #[Test]
    public function itFreesMarkedMembersOfAnEnum(): void
    {
        self::assertSame(
            ['dead', 'LEFT'],
            self::unusedOfOwn('namespace App; enum Own { #[Mapped] case One; #[Mapped] private const MEMBER = 1; private const LEFT = 2; #[Mapped] private function member() {} private function dead() {} }'),
        );
    }

    #[Test]
    public function itCountsWhatAMarkedMemberUses(): void
    {
        self::assertSame(
            ['dead'],
            self::unusedOfOwn('namespace App; class Own { #[Mapped(self::NAME)] private function member() { return $this->called(); } private const NAME = 1; private function called() {} private function dead() {} }'),
        );
    }

    #[Test]
    public function itKeepsTheReachOfAMarkedMagicMethod(): void
    {
        self::assertSame(
            ['property'],
            self::unusedOfOwn('namespace App; class Own { #[Mapped] private function __call($name, $arguments) {} private function reached() {} private $property; }'),
        );
    }

    private static function classWith(string $member): string
    {
        return <<<PHP
            namespace App;
            use SensitiveParameter as Hidden;
            use Vendor\\Handler;
            use Vendor\\Override;
            class Own { $member }
            PHP;
    }

    /** @return list<string> unused methods, properties and constants of `Own` */
    private static function unusedOfOwn(string $code): array
    {
        $metrics = UnusedPrivateMeasurement::byName(['Own.php' => "<?php\n" . $code]);
        $own = str_starts_with($code, 'namespace App;') ? 'App\Own' : 'Own';

        $names = [];
        foreach (['method', 'property', 'constant'] as $kind) {
            foreach ($metrics->entries("code-smell.unused-private.$kind:$own") as $entry) {
                $names[] = (string) $entry['name'];
            }
        }

        return $names;
    }
}
