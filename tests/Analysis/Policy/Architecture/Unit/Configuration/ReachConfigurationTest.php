<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Configuration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ReachValidator;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchMode;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewBinding;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(ReachValidator::class)]
#[CoversClass(ArchitectureConfigurationFactory::class)]
final class ReachConfigurationTest extends TestCase
{
    private const array BAN = ['name' => 'no-read', 'from' => 'web', 'to' => 'db', 'via' => 'unassigned'];
    private const array LAYERS = [['name' => 'web', 'suffix' => 'Page'], ['name' => 'db', 'suffix' => 'Store']];

    #[Test]
    public function itBindsOrderedEntryCriteriaWithoutInventingAView(): void
    {
        $configured = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file([
            'entry_points' => [[
                'patterns' => 'App\**',
                'suffix' => ['Command', 'Handler'],
                'match' => 'ALL',
                'attributes' => '\App\Route',
                'member_attributes' => 'App\Action',
                'implements' => '\stringable',
                'extends' => 'App\Base',
                'exclude' => ['suffix' => 'Test', 'match' => 'any'],
            ], ['suffix' => 'Controller']],
            'max_reach_work' => 1,
            'max_reach_output_bytes' => 77,
        ]))->views;
        self::assertNull($configured->classes);
        [$classes, $prepared] = (new ViewBinding($configured))->bind(self::createStub(DependencyGraphInterface::class), [], null);
        self::assertSame($classes, $prepared->classes);
        self::assertSame([], $prepared->all());
        self::assertSame(1, $prepared->maxReachWork);
        self::assertSame(77, $prepared->maxReachOutputBytes);
        self::assertSame($configured->entryPoints, $prepared->entryPoints);
        [$first, $second] = $prepared->entryPoints;
        self::assertSame(['App\**'], $first->patterns);
        self::assertSame(['Command', 'Handler'], $first->suffix);
        self::assertSame(MatchMode::All, $first->mode);
        self::assertSame(['App\Route'], $first->attributes);
        self::assertSame(['App\Action'], $first->memberAttributes);
        self::assertSame(['Stringable'], $first->implements);
        self::assertSame(['App\Base'], $first->extends);
        self::assertSame(['Test'], $first->exclude?->suffix);
        self::assertSame('architecture.entry_points[0].attributes', $first->namedTypes[0]->provenance->displayPath());
        self::assertSame(['Controller'], $second->suffix);
    }

    #[Test]
    public function itChecksReferencesAfterMergingAndPreservesSourceBindingsPerView(): void
    {
        $captured = ['name' => 'no-read', 'from' => 'web-{m}', 'to' => 'db-{m}', 'via' => 'any'];
        $views = (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::stacked(
            ['views' => ['default' => ['forbid_reach' => [self::BAN]], 'other' => ['forbid_reach' => [$captured]]]],
            ['views' => ['default' => ['layers' => self::LAYERS], 'other' => ['layers' => self::LAYERS]], 'entry_points' => [['suffix' => 'Page']]],
        ))->views;
        [, $prepared] = (new ViewBinding($views))->bind(self::createStub(DependencyGraphInterface::class), [], null);
        self::assertSame(100_000_000, $prepared->maxReachWork);
        self::assertSame(67_108_864, $prepared->maxReachOutputBytes);
        self::assertSame(['Page'], $prepared->entryPoints[0]->suffix);
        self::assertSame('unassigned', $prepared->get('default')->policy()->forbidReach[0]['via']);
        $ban = $prepared->get('other')->policy()->forbidReach[0];
        self::assertSame('no-read', $ban['name']);
        self::assertSame('any', $ban['via']);
        $binding = $ban['from']->matchSource('web-Order');
        self::assertNotNull($binding);
        self::assertTrue($ban['to']->matchesTarget('db-Order', $binding));
        self::assertFalse($ban['to']->matchesTarget('db-User', $binding));
    }

    #[Test]
    public function itReplacesAndClearsWholeLists(): void
    {
        $preset = ['layers' => self::LAYERS, 'forbid_reach' => [self::BAN], 'entry_points' => [['suffix' => 'Page']]];
        $factory = new ArchitectureConfigurationFactory();
        $default = $factory->fromResolved(ArchitectureDocument::file($preset))->views->get('default');
        self::assertSame('web', $default->policy()->forbidReach[0]['from']->originalString);
        $views = $factory->fromResolved(ArchitectureDocument::stacked($preset, ['entry_points' => [], 'forbid_reach' => []]))->views;
        self::assertSame([], $views->entryPoints);
        self::assertSame([], $views->get('default')->policy()->forbidReach);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidSyntax(): iterable
    {
        foreach (['name', 'from', 'to', 'via'] as $key) {
            $ban = self::BAN;
            unset($ban[$key]);
            yield 'missing ' . $key => [['forbid_reach' => [$ban]]];
        }
        foreach (['name' => 'Bad', 'via' => 'ANY', 'from' => '{', 'to' => 'db-{m}'] as $key => $value) {
            yield 'invalid ' . $key => [['forbid_reach' => [[...self::BAN, $key => $value]]]];
        }
        yield 'duplicate' => [['forbid_reach' => [self::BAN, self::BAN]]];
        yield 'unknown capture' => [['forbid_reach' => [[...self::BAN, 'from' => 'web-{m}', 'to' => 'db-{x}']]]];
        yield 'empty clause' => [['entry_points' => [[]]]];
        yield 'empty ban' => [['forbid_reach' => [[]]]];
        yield 'work' => [['max_reach_work' => 0]];
        yield 'bytes' => [['max_reach_output_bytes' => -1]];
        yield 'float' => [['max_reach_work' => 1.5]];
        foreach ([
            ['name' => 'web'], ['patterns' => 'App\{m}'], ['suffix' => '{m}'], ['match' => 'any'],
            ['exclude' => ['suffix' => 'Test']], ['suffix' => 'Page', 'exclude' => ['member_attributes' => 'App\{m}']],
            ['pending' => false], ['exposes' => []], ['attributes' => 'Short'], ['match' => 'bad', 'suffix' => 'Page'],
        ] as $index => $entry) {
            yield 'clause ' . $index => [['entry_points' => [$entry]]];
        }
    }

    /** @param array<string,mixed> $section */
    #[Test]
    #[DataProvider('invalidSyntax')]
    public function itRejectsMalformedWritersBeforeReplacement(array $section): void
    {
        $this->expectException(ConfigurationRefusal::class);
        ArchitectureDocument::stacked($section, ['entry_points' => [], 'forbid_reach' => [], 'max_reach_work' => 1, 'max_reach_output_bytes' => 1]);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidReferences(): iterable
    {
        yield 'no layers' => [['forbid_reach' => [self::BAN]]];
        yield 'unknown source' => [['layers' => [self::LAYERS[1]], 'forbid_reach' => [self::BAN]]];
        yield 'unknown target' => [['layers' => [self::LAYERS[0]], 'forbid_reach' => [self::BAN]]];
        yield 'mixed' => [['views' => ['web' => ['layers' => self::LAYERS]], 'forbid_reach' => []]];
    }

    /** @param array<string,mixed> $section */
    #[Test]
    #[DataProvider('invalidReferences')]
    public function itRequiresAConsistentPartition(array $section): void
    {
        $this->expectException(ConfigurationRefusal::class);
        (new ArchitectureConfigurationFactory())->fromResolved(ArchitectureDocument::file($section));
    }
}
