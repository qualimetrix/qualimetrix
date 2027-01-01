<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Configuration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Policy\Architecture\Allow\DirectionGrants;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\AllowValidator;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureSection;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\CarriedValueForm;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\DirectionUsesDecoder;
use Qualimetrix\Analysis\Policy\Architecture\View\DirectionUse;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(DirectionUsesDecoder::class)]
#[CoversClass(DirectionGrants::class)]
#[CoversClass(DirectionUse::class)]
#[CoversClass(AllowValidator::class)]
#[CoversClass(ArchitectureSection::class)]
#[CoversClass(CarriedValueForm::class)]
final class DirectionUsesTest extends TestCase
{
    private const array PAIR = ['from' => 'app-a', 'to' => 'api-b'];
    private const array DIRECTION = self::PAIR + ['roots' => ['src/', '.']];
    private const array RESERVE = self::PAIR + ['category' => 'directions', 'reason' => 'scheduled'];
    private const array USES = ['directions' => [self::DIRECTION], 'reserves' => [self::RESERVE]];
    private const array VIEW = [
        'layers' => [
            ['name' => 'app-a', 'patterns' => ['App']],
            ['name' => 'api-b', 'patterns' => ['Api']],
            ['name' => 'pkg-{m}', 'patterns' => ['Pkg\\{m}']],
        ],
        'required_roots' => ['src' => ['app-a'], '.' => ['app-a']],
        'allow' => ['app-a' => ['api-b']],
        'require_use' => self::USES,
    ];

    #[Test]
    public function itKeepsIndividualWritersAndOriginalGrantOffsetsAcrossReplacements(): void
    {
        $grant = ['target' => 'api-b', 'relations' => ['runtime_check', 'docblock', 'catch']];
        $document = ArchitectureDocument::stacked(
            ['requireUse' => ['directions' => [self::DIRECTION]]],
            ['allow' => ['app-a' => ['pkg-X', 'pkg-X', $grant], 'app-{m}' => ['api-{m}']]],
            ['require-use' => ['reserves' => [self::RESERVE]], 'coverage' => null,
                'layers' => self::VIEW['layers'], 'required_roots' => self::VIEW['required_roots']],
        );
        $view = (new ArchitectureConfigurationFactory())->fromResolved($document)->views->get('default');
        $uses = DirectionUsesDecoder::fromSection($document->get('architecture'));
        self::assertEquals(['default' => $view->declarations->directionUses], $uses);
        $use = $uses['default'][0];
        self::assertSame(['.', 'src'], $use->roots);
        self::assertSame(['catch', 'docblock', 'instanceof'], $use->relations);
        self::assertSame('scheduled', $use->reserve);
        self::assertNotNull($use->source);
        self::assertNotNull($use->grantSource);
        self::assertSame('preset-0', $use->source->origin->locator());
        self::assertSame(['architecture', 'requireUse', 'directions', '0'], $use->source->path);
        self::assertSame('preset-1', $use->grantSource->origin->locator());
        self::assertSame(['architecture', 'allow', 'app-a', '2'], $use->grantSource->path);
        self::assertSame(ArchitectureDocument::FILE, $use->reserveSource?->origin->locator());
        self::assertSame(['architecture', 'require-use', 'reserves', '0'], $use->reserveSource->path);
    }

    #[Test]
    public function itReplacesEachListSeparatelyAndAcceptsAnExactTemplateInstance(): void
    {
        $next = ['to' => 'pkg-Order'] + self::DIRECTION;
        $document = ArchitectureDocument::stacked(['views' => ['api' => self::VIEW, 'other' => self::VIEW]], [
            'views' => [
                'api' => ['require_use' => ['directions' => [$next], 'reserves' => []], 'allow' => ['app-a' => ['pkg-Order']]],
                'other' => ['requireUse' => ['reserves' => []]],
            ],
        ]);
        $views = (new ArchitectureConfigurationFactory())->fromResolved($document)->views;
        $uses = DirectionUsesDecoder::fromSection($document->get('architecture'));
        foreach (['api' => 'pkg-Order', 'other' => 'api-b'] as $name => $target) {
            self::assertEquals($views->get($name)->declarations->directionUses, $uses[$name]);
            self::assertCount(1, $uses[$name]);
            $use = $uses[$name][0];
            self::assertSame($target, $use->to);
            self::assertNull($use->reserve);
            self::assertNull($use->reserveSource);
            self::assertNull($use->relations);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformed(): iterable
    {
        foreach ([null, [], false, [1], ['pairs' => []], ['directions' => null], ['reserves' => null] + self::USES,
            ['directions' => []], ['directions' => [null]], ['directions' => [self::DIRECTION, self::DIRECTION]],
            ['reserves' => [self::RESERVE, self::RESERVE]]] as $i => $value) {
            yield 'shape ' . $i => [$value];
        }
        foreach ([['from' => null], ['extra' => null], ['to' => 'app-a'], ['from' => 'app-*'], ['to' => 'pkg-{m}'],
            ['to' => "api-b\n"], ['roots' => []], ['roots' => ['src', 'src/']], ['roots' => ['../src']], ['roots' => [null]]] as $i => $change) {
            yield 'direction ' . $i => [['directions' => [$change + self::DIRECTION]]];
        }
        foreach ([['category' => 'exports'], ['reason' => "\u{00a0}"], ['reason' => null], ['to' => '*'], ['extra' => 1]] as $i => $change) {
            yield 'reserve ' . $i => [['reserves' => [$change + self::RESERVE]]];
        }
        foreach (array_keys(self::DIRECTION) as $key) {
            yield 'missing direction ' . $key => [['directions' => [array_diff_key(self::DIRECTION, [$key => true])]]];
        }
        foreach (array_keys(self::RESERVE) as $key) {
            yield 'missing reserve ' . $key => [['reserves' => [array_diff_key(self::RESERVE, [$key => true])]]];
        }
    }

    #[Test]
    #[DataProvider('malformed')]
    public function itRejectsAnInvalidImportBeforeReplacement(mixed $value): void
    {
        try {
            ArchitectureDocument::compose(
                ArchitectureDocument::fileLayer(['views' => ['api' => ['require-use' => $value]]], '/project/import.yaml'),
                ArchitectureDocument::fileLayer(['views' => ['api' => self::VIEW]]),
            );
            self::fail('Expected an invalid import.');
        } catch (ConfigurationRefusal $error) {
            self::assertSame('/project/import.yaml', $error->sources()[0]->locator());
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidReferences(): iterable
    {
        yield 'no directions' => [['require_use' => ['reserves' => []]]];
        yield 'mixed' => [['views' => ['api' => self::VIEW], 'require_use' => self::USES]];
        yield 'missing root' => [['required_roots' => ['.' => ['app-a']]] + self::VIEW];
        yield 'wrong layer' => [['required_roots' => ['src' => ['api-b'], '.' => ['app-a']]] + self::VIEW];
        yield 'wrong reserve' => [['require_use' => ['reserves' => [['to' => 'pkg-A'] + self::RESERVE]] + self::USES] + self::VIEW];
        yield 'unknown target' => [['allow' => ['app-a' => ['missing']]] + self::VIEW];
        yield 'template source' => [['required_roots' => ['src' => ['pkg-a']]] + self::VIEW];
        $grant = ['target' => 'api-b', 'relations' => ['new']];
        foreach ([
            'none' => [],
            'wildcard only' => ['*' => ['api-b']],
            'bare duplicate' => ['app-a' => ['api-b', 'api-b']],
            'long duplicate' => ['app-a' => [$grant, ['target' => 'api-b', 'relations' => ['extends']]]],
            'glob' => ['app-a' => ['api-?', $grant]],
            'broad source' => ['app-*' => ['api-b'], 'app-a' => [$grant]],
            'cross capture' => ['app-{m}' => [['target' => 'api-{m}', 'allow_cross_instance' => true]], 'app-a' => [$grant]],
            'bound capture' => ['app-{m}' => ['api-b'], 'app-a' => [$grant]],
        ] as $case => $allow) {
            yield $case => [['allow' => $allow] + self::VIEW];
        }
    }

    /** @param array<string, mixed> $section */
    #[Test]
    #[DataProvider('invalidReferences')]
    public function itRequiresUnambiguousReferencesOnBothPaths(array $section): void
    {
        $document = ArchitectureDocument::file($section);
        try {
            DirectionUsesDecoder::fromSection($document->get('architecture'));
            self::fail('Expected a refusal before filtering.');
        } catch (ConfigurationRefusal $error) {
            $this->expectException(ConfigurationRefusal::class);
            $this->expectExceptionMessage($error->summary());
            (new ArchitectureConfigurationFactory())->fromResolved($document);
        }
    }

    #[Test]
    public function itAllowsSavedPolicyWithoutAuthorship(): void
    {
        $use = new DirectionUse('app-a', 'api-b', ['src'], 'reserved');
        self::assertNull($use->source);
        self::assertNull($use->grantSource);
        self::assertNull($use->reserveSource);
        self::assertSame('reserved', $use->reserve);
    }

    #[Test]
    public function itKeepsTheOriginalPolicyWhenALocalReplacementChangesTheGrant(): void
    {
        $document = ArchitectureDocument::compose(
            ArchitectureDocument::fileLayer(self::VIEW),
            ArchitectureDocument::presetLayer([
                'allow' => ['app-a' => [['target' => 'api-b', 'relations' => ['new']]]],
                'require_use' => ['reserves' => []],
            ], 'local'),
        );
        $project = DirectionUsesDecoder::fromSection($document->projectPolicy()->get('architecture'))['default'][0];
        $effective = DirectionUsesDecoder::fromSection($document->get('architecture'))['default'][0];
        self::assertNull($project->relations);
        self::assertSame('scheduled', $project->reserve);
        self::assertSame(['new'], $effective->relations);
        self::assertNull($effective->reserve);
        self::assertSame('local', $effective->grantSource?->origin->locator());
        self::assertSame(ArchitectureDocument::FILE, $project->grantSource?->origin->locator());
    }

    #[Test]
    public function itDoesNotUseALocalGrantToResolveTheProjectPolicy(): void
    {
        $document = ArchitectureDocument::stacked(['allow' => self::VIEW['allow']], array_diff_key(self::VIEW, ['allow' => true]));
        self::assertCount(1, DirectionUsesDecoder::fromSection($document->get('architecture')));
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage('exactly one explicit allow');
        DirectionUsesDecoder::fromSection($document->projectPolicy()->get('architecture'));
    }
}
