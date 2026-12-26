<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\DocumentationCensus;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Qualimetrix\Analysis\Configuration\ConfigSchema;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationOrigin;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationSource;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\ComputedMetricDefaults;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricDefinitionCatalogInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricName;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelUniverseInterface;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureSection;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\LongFormAllowEntryNormalizer;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\SymbolLevel;
use Qualimetrix\Infrastructure\Console\Application\Application;
use Qualimetrix\Infrastructure\Console\Application\CommandLoading\ProductCommandLoader;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Manual\ArticlePrinter;
use Qualimetrix\Infrastructure\Console\Manual\Extent;
use Qualimetrix\Infrastructure\Console\Manual\ManCommand;
use Qualimetrix\Infrastructure\Console\Manual\ManualCommandLine;
use Qualimetrix\Infrastructure\Console\Manual\ManualDesk;
use Qualimetrix\Infrastructure\Console\Manual\ManualPointer;
use Qualimetrix\Infrastructure\Console\Refusal\MachineReadableFormats;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Infrastructure\Rule\RuleRegistryInterface;
use Qualimetrix\Manual\Address\Entry;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\Contract\Catalog;
use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\Manual\Page\CompactPage;
use Qualimetrix\Manual\Page\PageLine;
use Qualimetrix\Manual\Rendering\CompactRenderer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClassConstant;
use SplFileInfo;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Filesystem\Path;
use Throwable;

/**
 * Holds the addresses of the manual against what the product registers. A name
 * without an address sends whoever reads it in a finding or an error to a
 * refusal; an address under a wrong heading opens a wrong article.
 *
 * The population of every check comes from a registry of the product, never
 * from the manual. Guides have no registry, so nothing checks their names.
 */
final class ManualAddressesTest extends TestCase
{
    private static ?ManualIndex $index = null;

    #[Test]
    public function itGivesAnAddressToEveryRegisteredNameAndToNothingElse(): void
    {
        $universe = self::universe();
        $rules = [];
        foreach ($universe->ruleNames() as $rule) {
            $rules[] = $rule;
            $rules[] = explode('.', $rule)[0];
            foreach ($universe->channelsProducedBy($rule) as $channel) {
                $rules[] = $channel->code;
            }
        }
        $architecture = [...array_keys((new ArchitectureSection())->declaration()->schema->fields), ...self::nestedArchitectureKeys()];

        foreach ([
            [Catalog::Rule, [...$rules, 'health', 'computed']],
            [Catalog::Metric, array_values(array_diff(array_keys(self::publishedKeys()), array_map(static fn(Entry $entry): string => $entry->address->name, self::index()->entries(Catalog::Rule))))],
            [Catalog::Config, [...ConfigSchema::allowedRootKeys(), ...array_map(static fn(string $key): string => 'architecture.' . $key, $architecture)]],
            [Catalog::Command, array_keys(ProductCommandLoader::NAMES)],
            [Catalog::Format, MachineReadableFormats::knownFormats()],
        ] as [$catalog, $registered]) {
            $registered = array_values(array_unique($registered));
            sort($registered);
            self::assertGreaterThan(5, \count($registered));

            $addressed = array_map(static fn(Entry $entry): string => $entry->address->name, self::index()->entries($catalog));
            sort($addressed);

            self::assertSame($registered, $addressed, \sprintf(
                'The catalog "%s" of the manual and the registry differ. Add or remove `<!-- man: %1$s NAME -->` below the heading that describes the name.',
                $catalog->value,
            ));
        }
    }

    /**
     * The keys of a layer, of a permission and those only a view has. A name or a
     * target needs no article; the keys of `forbid_reach` and `entry_points` are
     * explained with them.
     *
     * @return list<string>
     */
    private static function nestedArchitectureKeys(): array
    {
        $fields = (new ArchitectureSection())->declaration()->schema->fields;
        $layer = $fields['layers']->element->fields ?? [];
        $view = $fields['views']->entry->fields ?? [];
        $permission = (new ReflectionClassConstant(LongFormAllowEntryNormalizer::class, 'KEYS'))->getValue();
        self::assertIsArray($permission);
        self::assertNotSame([], $layer);
        self::assertNotSame([], $view);

        return [
            ...array_map(static fn(string $key): string => 'layers.' . $key, array_values(array_diff(array_keys($layer), ['name']))),
            ...array_map(static fn(string $key): string => 'views.NAME.' . $key, array_values(array_diff(array_keys($view), array_keys($fields)))),
            ...array_map(static fn(string $key): string => 'allow.NAME.' . $key, array_values(array_diff($permission, ['target']))),
        ];
    }

    /** A key a report publishes and no page explains leaves its reader guessing from the name. */
    #[Test]
    public function itExplainsEveryPublishedMetricKeyWithItsLevels(): void
    {
        $published = self::publishedKeys();
        ksort($published);
        foreach (['metrics.md', 'metrics.ru.md'] as $page) {
            preg_match_all('/^\| `([^`]+)` +\| \S.*? \| ([a-z, ]+?) +\|$/m', (string) file_get_contents(\dirname(__DIR__, 2) . '/manual/reference/' . $page), $rows);
            $explained = array_combine($rows[1], $rows[2]);
            ksort($explained);

            self::assertCount(\count($rows[1]), $explained, 'A key stands twice in ' . $page);
            self::assertSame($published, $explained, $page);
        }
    }

    /** @return array<string, string> the levels by base key */
    private static function publishedKeys(): array
    {
        $container = (new ContainerFactory())->configure();
        $container->getAlias(MetricDefinitionCatalogInterface::class)->setPublic(true);
        $container->compile();
        $catalog = $container->get(MetricDefinitionCatalogInterface::class);
        \assert($catalog instanceof MetricDefinitionCatalogInterface);

        $keys = [];
        foreach ($catalog->all() as $definition) {
            if (MetricName::base($definition->name) === $definition->name) {
                $keys[$definition->name] = implode(', ', array_map(static fn(SymbolLevel $level): string => $level->value, $definition->publicationLevels()));
            }
        }
        // Stored as entries for the rule; a report publishes only their total.
        unset($keys[MetricName::CODE_SMELL_UNUSED_PRIVATE_METHOD], $keys[MetricName::CODE_SMELL_UNUSED_PRIVATE_PROPERTY], $keys[MetricName::CODE_SMELL_UNUSED_PRIVATE_CONSTANT]);

        return $keys;
    }

    #[Test]
    public function itPutsTheAddressOfARuleOnTheArticleThatDescribesIt(): void
    {
        $library = new ManualLibrary(\dirname(__DIR__, 2) . '/manual');
        $described = [];
        foreach ($library->pages() as $page) {
            preg_match_all('/^\*\*Rule ID:\*\* `([^`]+)`/m', $library->source($page), $matches);
            $described = [...$described, ...$matches[1]];
        }
        self::assertGreaterThan(50, \count($described));

        $universe = self::universe();
        foreach ($described as $rule) {
            self::assertStringContainsString('**Rule ID:** `' . $rule . '`', self::textOf($rule), \sprintf('The article at "rule %s" describes another rule.', $rule));
            foreach ($rule === 'computed' ? [] : $universe->channelsProducedBy($rule) as $channel) {
                self::assertStringContainsString($channel->code, self::textOf($channel->code), \sprintf('The article at "rule %s" does not mention it.', $channel->code));
            }
        }
    }

    #[Test]
    public function itAnswersForUnknownNamesOnlyWhereProjectsDefineThem(): void
    {
        self::assertSame(['rule computed'], array_map(static fn(Entry $entry): string => $entry->address->catalog->value . ' ' . $entry->address->name, self::index()->families()));
    }

    #[Test]
    public function itStatesTheDefaultLimitsOfEveryHealthScore(): void
    {
        foreach (ComputedMetricDefaults::getDefaults() as $name => $definition) {
            self::assertStringContainsString(
                \sprintf('**Default limits:** warning %d, error %d;', $definition->warningThreshold, $definition->errorThreshold),
                self::textOf($name),
            );
        }
    }

    /** A link into text that only the website shows opens the nearest entry instead, which says nothing about it. */
    #[Test]
    public function itPrintsWhatRelatedEntriesLeadTo(): void
    {
        $library = new ManualLibrary(\dirname(__DIR__, 2) . '/manual');
        $links = 0;
        $left = [];
        foreach ($library->pages() as $page) {
            preg_match_all('/^\*\*See also:\*\*\n\n((?:- .*(?:\n|$))+)/m', $library->source($page), $blocks);
            preg_match_all('/\]\(([^)#]*)#([^)]+)\)/', implode('', $blocks[1]), $targets, \PREG_SET_ORDER);
            foreach ($targets as [, $path, $anchor]) {
                ++$links;
                $target = $path === '' ? $page : RelativePath::fromString(Path::canonicalize(\dirname($page->value()) . '/' . $path));
                $anchors = array_map(static fn(PageLine $line): ?string => $line->anchor, CompactPage::fromSource($library->source($target))->lines);
                if (!\in_array($anchor, $anchors, true)) {
                    $left[] = \sprintf('%s: %s#%s', $page->value(), $target->value(), $anchor);
                }
            }
        }

        self::assertGreaterThan(100, $links);
        self::assertSame([], $left);
    }

    /** A heading whose text only the website shows is listed as a section and opens as an empty one. */
    #[Test]
    public function itHasTextBelowEveryHeading(): void
    {
        $empty = [];
        foreach (self::index()->entries() as $entry) {
            foreach ([$entry->article->text, ...$entry->article->text->descendants()] as $section) {
                $text = array_filter(\array_slice($section->lines(), 1, \count($section->lines()) - 1 - \count($section->seeAlso())), static fn(PageLine $line): bool => preg_match('/^\s*(?:<!--.*-->|---|)\s*$/', $line->text) !== 1);
                if ($text === [] && $entry->article->nested === []) {
                    $empty[] = $entry->address->name . ': ' . $section->title;
                }
            }
        }

        self::assertSame([], $empty);
    }

    #[Test]
    public function itAnswersEveryCommandItPrints(): void
    {
        $desk = new ManualDesk(self::index(), new ArticlePrinter(new CompactRenderer(new ManualCommandLine(self::index()))));
        $texts = [$desk->answer([], Extent::Excerpt)];
        foreach (Catalog::cases() as $catalog) {
            $texts[] = $desk->answer([$catalog->value], Extent::Excerpt);
        }
        foreach (self::index()->entries() as $entry) {
            $words = [$entry->address->catalog->value, $entry->address->name];
            $texts[] = $desk->answer($words, Extent::Excerpt);
            $texts[] = $desk->answer($words, Extent::Whole);
            foreach ($entry->article->text->descendants() as $section) {
                $texts[] = $desk->answer([...$words, $section->name], Extent::Excerpt);
            }
        }

        preg_match_all('/\bqmx man((?: [\w.:@-]+)*)(?=[`)\s])/', implode("\n", $texts), $matches);
        $commands = array_unique($matches[1]);
        self::assertGreaterThan(300, \count($commands), 'The manual prints fewer commands than it has entries.');

        self::assertAnswers($commands);
    }

    /** The population is what the product registers and what its sources write, never the manual. */
    #[Test]
    public function itAnswersEveryPointerTheProductPrints(): void
    {
        $at = static fn(string ...$path): string => ManualPointer::to(ConfigurationRefusal::atConfigFileKey('qmx.yaml', RefusedPosition::open(array_values($path), 'x'), 'x'), 'check');
        $preset = ConfigurationOrigin::of(ConfigurationSource::Preset, 'x');
        $pointers = [
            ManualPointer::to(null, null),
            ManualPointer::to(ConfigurationRefusal::aboutBaselineFileDocument('b.json', 'x'), 'check'),
            ManualPointer::to(ConfigurationRefusal::at($preset, RefusedPosition::closed(['x'], 'x', ['ci']), 'x'), 'check'),
            ...array_map($at, ConfigSchema::allowedRootKeys()),
            ...array_map(static fn(string $rule): string => $at('rules', $rule, 'warning'), self::universe()->ruleNames()),
            ...array_map(static fn(string $key): string => $at('architecture', $key . '[0]', 'x'), array_keys((new ArchitectureSection())->declaration()->schema->fields)),
            ...array_map(static fn(string $command): string => ManualPointer::to(null, $command), array_keys(ProductCommandLoader::NAMES)),
        ];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src/Reporting', FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof SplFileInfo);
            preg_match_all('/\bqmx man(?: [a-z][\w.-]*)+/', $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '', $matches);
            $pointers = [...$pointers, ...$matches[0]];
        }
        self::assertContains('qmx man guide modular-monolith-boundaries', $pointers);

        self::assertAnswers(array_map(static fn(string $pointer): string => substr($pointer, \strlen('qmx man')), array_unique($pointers)));
    }

    /**
     * An option stands in scripts and in `--help` as one line; without a place here nothing says more.
     * Judges names: another meaning of a described name in a second command passes.
     */
    #[Test]
    public function itDescribesEveryOption(): void
    {
        $loader = new ProductCommandLoader(static fn() => (new ContainerFactory())->create());
        $application = Application::forProduct(static fn(): ContainerInterface => (new ContainerFactory())->create(), OutOfMemoryHint::register());
        $options = $application->getDefinition()->getOptions();
        foreach (array_keys(ProductCommandLoader::NAMES) as $name) {
            $options += $loader->get($name)->getDefinition()->getOptions();
        }
        $rules = (new ContainerFactory())->create()->get(RuleRegistryInterface::class);
        \assert($rules instanceof RuleRegistryInterface);
        $flags = $rules->getAllCliAliases();
        self::assertGreaterThan(50, \count($options));
        self::assertGreaterThan(50, \count($flags));

        self::assertSame([], array_values(array_filter(array_keys($options + $flags), static fn(string $name): bool => self::index()->optionPlaces('--' . $name) === [])));
    }

    /** @param array<string> $commands the words after `qmx man` */
    private static function assertAnswers(array $commands): void
    {
        // Through the real definition: a word may look like an option to it.
        $command = new ManCommand(new ManualDesk(self::index(), new ArticlePrinter(new CompactRenderer(new ManualCommandLine(self::index())))));
        $dead = [];
        foreach ($commands as $words) {
            $arguments = array_values(array_filter(explode(' ', $words), static fn(string $word): bool => $word !== ''));
            try {
                $command->run(new ArgvInput(['man', ...$arguments]), new NullOutput());
            } catch (Throwable $failure) {
                $dead[] = 'qmx man' . $words . ': ' . strtok($failure->getMessage(), "\n");
            }
        }

        self::assertSame([], $dead);
    }

    private static function textOf(string $code): string
    {
        $found = self::index()->find(Catalog::Rule, $code);
        self::assertCount(1, $found, $code);

        // Rendered, because the address itself is a comment in the source and names the code.
        return new CompactRenderer(new ManualCommandLine(self::index()))->render($found[0]->article->page, $found[0]->article->text->lines());
    }

    private static function index(): ManualIndex
    {
        return self::$index ??= new ManualIndex(new ManualLibrary(\dirname(__DIR__, 2) . '/manual'));
    }

    private static function universe(): ChannelUniverseInterface
    {
        $universe = (new ContainerFactory())->create()->get(ChannelUniverseInterface::class);
        \assert($universe instanceof ChannelUniverseInterface);

        return $universe;
    }
}
