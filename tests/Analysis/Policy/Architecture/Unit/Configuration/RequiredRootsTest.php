<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Configuration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureSection;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\CarriedValueForm;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\Expansion\TemplateEvidence;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRootPath;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRootsDecoder;
use Qualimetrix\Tests\Analysis\Policy\Architecture\Support\ArchitectureDocument;

#[CoversClass(ArchitectureSection::class)]
#[CoversClass(CarriedValueForm::class)]
#[CoversClass(RequiredRootPath::class)]
#[CoversClass(RequiredRoots::class)]
#[CoversClass(RequiredRootsDecoder::class)]
final class RequiredRootsTest extends TestCase
{
    private const array LAYERS = [
        ['name' => 'app', 'patterns' => ['App']],
        ['name' => 'external', 'patterns' => ['Lib']],
        ['name' => 'pkg-{m}', 'patterns' => ['Pkg\\{m}']],
    ];

    #[Test]
    public function itComposesByCanonicalPathAndRetainsOnlyTheWinningWriters(): void
    {
        $document = ArchitectureDocument::stacked([
            'required_roots' => ['src' => ['replaced'], 'src/B' => ['external', 'app'], '.' => ['app']],
            'required_root_exceptions' => ['src/B/β.php' => 'generated', 'src/A.php' => 'old'],
        ], [
            'layers' => self::LAYERS,
            'requiredRoots' => ['src/' => ['external']],
            'required-root-exceptions' => ['src/A.php' => 'new'],
        ]);
        self::assertSame(['external'], $document->get('architecture', 'required_roots', 'src')?->plain());
        $view = (new ArchitectureConfigurationFactory())->fromResolved($document)->views->get('default');
        $policy = $view->declarations->requiredRoots;
        self::assertEquals(RequiredRootsDecoder::fromSection($document->get('architecture'))['default'], $policy);
        self::assertSame(['.' => ['app'], 'src' => ['external'], 'src/B' => ['app', 'external']], $policy->roots);
        self::assertSame(['src/A.php' => 'new', 'src/B/β.php' => 'generated'], $policy->exceptions);
        self::assertSame(['architecture', 'requiredRoots', 'src/'], $policy->rootSources['src']->path);
        self::assertSame('preset-0', $policy->rootSources['src/B']->origin->locator());
        self::assertSame(ArchitectureDocument::FILE, $policy->exceptionSources['src/A.php']->origin->locator());
        self::assertSame('preset-0', $policy->exceptionSources['src/B/β.php']->origin->locator());
        self::assertSame('src/B', $policy->deepestRoot('src/B/β.php'));
        self::assertSame('src', $policy->deepestRoot('src/BB/X.php'));
        self::assertSame('.', $policy->deepestRoot('Src/B/X.php'));
        self::assertSame('.', $policy->deepestRoot('X.php'));
        self::assertSame($policy, $view->withExpansion([], new TemplateEvidence(), new ClassContextFactory())->declarations->requiredRoots);
        self::assertSame(['src' => ['external']], RequiredRootsDecoder::fromSection($document->projectPolicy()->get('architecture'))['default']->roots);
    }

    #[Test]
    public function itFindsTheDeepestDirectoryAmongByteSortedNeighbours(): void
    {
        $roots = ['src/β', 'src/B', 'src/B-old', 'src/B/sub', 'src/B.sub', 'src/B/sub/child', 'src/B2', 'src', 'src-other', 'src/α'];
        $policy = new RequiredRoots(array_fill_keys($roots, ['app']));
        foreach ([
            'src' => null,
            'src/B' => 'src',
            'src/B/sub' => 'src/B',
            'src/B/sub/child/F.php' => 'src/B/sub/child',
            'src/B/sub/children/F.php' => 'src/B/sub',
            'src/B/substitute/F.php' => 'src/B',
            'src/B-old/F.php' => 'src/B-old',
            'src/B.sub/F.php' => 'src/B.sub',
            'src/B2/F.php' => 'src/B2',
            'src/B20/F.php' => 'src',
            'src/β/F.php' => 'src/β',
            'src/γ/F.php' => 'src',
            'src-other/F.php' => 'src-other',
            'src2/F.php' => null,
            'Src/F.php' => null,
        ] as $file => $expected) {
            self::assertSame($expected, $policy->deepestRoot($file), $file);
        }
    }

    #[Test]
    public function itResolvesDeepExceptionsWithoutRequiringAnExplicitRootPerSegment(): void
    {
        $prefix = str_repeat('a/', 32_000);
        $file = $prefix . 'file.php';
        $document = ArchitectureDocument::file([
            'layers' => self::LAYERS,
            'required_roots' => ['.' => ['app']],
            'required_root_exceptions' => [$file => 'generated'],
        ]);
        $policy = RequiredRootsDecoder::fromSection($document->get('architecture'))['default'];
        self::assertSame('.', $policy->deepestRoot($file));
        self::assertSame([$file => 'generated'], $policy->exceptions);
        $nested = new RequiredRoots(['a' => ['app'], $prefix . 'x' => ['app'], $prefix . 'y' => ['app']]);
        self::assertSame('a', $nested->deepestRoot($file));
        self::assertSame($prefix . 'y', $nested->deepestRoot($prefix . 'y/file.php'));
    }

    #[Test]
    public function itResolvesEachNamedViewIndependentlyAfterComposition(): void
    {
        $document = ArchitectureDocument::stacked(['views' => [
            'roles' => ['required_root_exceptions' => ['src/A.php' => 'generated']],
            'api' => ['required_roots' => ['src/' => ['app']]],
        ]], ['views' => [
            'roles' => ['layers' => self::LAYERS, 'required_roots' => ['src' => ['external']]],
            'api' => ['layers' => self::LAYERS, 'required_root_exceptions' => ['src/A.php' => 'legacy']],
        ]]);
        $views = (new ArchitectureConfigurationFactory())->fromResolved($document)->views;
        $policies = RequiredRootsDecoder::fromSection($document->get('architecture'));
        foreach (['roles', 'api'] as $name) {
            self::assertEquals($policies[$name], $views->get($name)->declarations->requiredRoots);
        }
        self::assertSame(['src/A.php' => 'generated'], $policies['roles']->exceptions);
        self::assertSame(['src/A.php' => 'legacy'], $policies['api']->exceptions);
        self::assertNull($policies['api']->deepestRoot('src2/A.php'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidEntries(): iterable
    {
        foreach (['', '/', '/src', './src', 'src//', 'src//B', 'a/../b', 'a/.', 'C:/x', 'src\\B', 'phar://x', 'src/*', 'src/?', '[a]', 'x/.git', 'vendor', 'a/node_modules/x', "a\x00b", "a\nb"] as $path) {
            yield 'path ' . rawurlencode($path) => [['required_roots' => [$path => ['app']]]];
        }
        foreach ([null, false, [], 'app', ['app', 'app'], ['*'], ['pkg-{m}'], ['App'], ["app\n"], [42]] as $i => $names) {
            yield 'layers ' . $i => [['required_roots' => ['src' => $names]]];
        }
        foreach ([false, null, '', '  ', "\u{00a0}", []] as $i => $reason) {
            yield 'reason ' . $i => [['required_root_exceptions' => ['src/A.php' => $reason]]];
        }
        foreach (['a.php/', 'A.PHP', 'a.txt', './a.php', 'a/*.php', '.git/a.php', '../a.php'] as $path) {
            yield 'exception ' . $path => [['required_root_exceptions' => [$path => 'generated']]];
        }
        yield 'duplicate normalized' => [['required_roots' => ['src/' => ['app'], 'src' => ['external']]]];
        yield 'duplicate alias' => [['required_roots' => ['src' => ['app']], 'requiredRoots' => ['src/' => ['app']]]];
    }

    /** @param array<string, mixed> $section */
    #[Test]
    #[DataProvider('invalidEntries')]
    public function itRefusesMalformedEntriesBeforeReplacement(array $section): void
    {
        try {
            ArchitectureDocument::stacked($section, [
                'layers' => self::LAYERS,
                'required_roots' => ['src/' => ['app']],
                'required_root_exceptions' => ['src/A.php' => 'new'],
            ]);
            self::fail('Expected a refusal in the first layer.');
        } catch (ConfigurationRefusal $error) {
            self::assertSame('preset-0', $error->sources()[0]->locator());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidCombinations(): iterable
    {
        $views = ['views' => ['roles' => ['layers' => self::LAYERS]]];
        yield 'mixed root' => [$views + ['required_roots' => ['src' => ['app']]], 'Cannot combine'];
        yield 'mixed exception' => [$views + ['required_root_exceptions' => ['src/A.php' => 'reason']], 'Cannot combine'];
        yield 'no layers' => [['required_roots' => ['src' => ['app']]], 'unknown layer'];
        yield 'possible instance' => [['layers' => self::LAYERS, 'required_roots' => ['src' => ['pkg-a']]], 'unknown layer'];
        yield 'sibling' => [[
            'layers' => self::LAYERS, 'required_roots' => ['src' => ['app']], 'required_root_exceptions' => ['src2/A.php' => 'reason'],
        ], 'outside'];
        yield 'another view' => [['views' => [
            'api' => ['layers' => self::LAYERS, 'required_root_exceptions' => ['src/A.php' => 'reason']],
            'roles' => ['layers' => self::LAYERS, 'required_roots' => ['src' => ['app']]],
        ]], 'outside'];
    }

    /** @param array<string, mixed> $section */
    #[Test]
    #[DataProvider('invalidCombinations')]
    public function itRefusesInvalidRelationsAfterComposition(array $section, string $reason): void
    {
        $document = ArchitectureDocument::file($section);
        $this->expectException(ConfigurationRefusal::class);
        $this->expectExceptionMessage($reason);
        (new ArchitectureConfigurationFactory())->fromResolved($document);
    }

    #[Test]
    public function itDoesNotLetALocalLayerSupplyAMissingProjectReference(): void
    {
        $document = ArchitectureDocument::stacked(['layers' => self::LAYERS], ['required_roots' => ['src/' => ['app']]]);
        self::assertSame(['src' => ['app']], RequiredRootsDecoder::fromSection($document->get('architecture'))['default']->roots);
        try {
            RequiredRootsDecoder::fromSection($document->projectPolicy()->get('architecture'));
            self::fail('The project alone has no layer named app.');
        } catch (ConfigurationRefusal $error) {
            self::assertSame(['architecture', 'required_roots', 'src/', '0'], $error->position()?->segments);
            self::assertSame('app', $error->position()->written);
        }
    }
}
