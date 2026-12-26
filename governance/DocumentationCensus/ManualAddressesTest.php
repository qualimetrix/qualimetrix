<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\DocumentationCensus;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Configuration\ConfigSchema;
use Qualimetrix\Analysis\Finding\Contract\Channel\ChannelUniverseInterface;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureSection;
use Qualimetrix\Infrastructure\Console\Application\CommandLoading\ProductCommandLoader;
use Qualimetrix\Infrastructure\Console\Manual\ArticlePrinter;
use Qualimetrix\Infrastructure\Console\Manual\Extent;
use Qualimetrix\Infrastructure\Console\Manual\ManualCommandLine;
use Qualimetrix\Infrastructure\Console\Manual\ManualDesk;
use Qualimetrix\Infrastructure\Console\Refusal\MachineReadableFormats;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Manual\Address\Entry;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\Contract\Catalog;
use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\Manual\Page\PageLine;
use Qualimetrix\Manual\Rendering\CompactRenderer;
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
        $architecture = array_keys((new ArchitectureSection())->declaration()->schema->fields);

        foreach ([
            [Catalog::Rule, [...$rules, 'health', 'computed', 'computed.*']],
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
        }

        preg_match_all('/\bqmx man((?: [\w.:@-]+)*)(?=[`)\s])/', implode("\n", $texts), $matches);
        $commands = array_unique($matches[1]);
        self::assertGreaterThan(300, \count($commands), 'The manual prints fewer commands than it has entries.');

        $dead = [];
        foreach ($commands as $command) {
            $words = array_values(array_filter(explode(' ', $command), static fn(string $word): bool => $word !== '' && $word !== '--full'));
            try {
                $desk->answer($words, Extent::Excerpt);
            } catch (Throwable $failure) {
                $dead[] = 'qmx man' . $command . ': ' . strtok($failure->getMessage(), "\n");
            }
        }

        self::assertSame([], $dead);
    }

    private static function textOf(string $code): string
    {
        $found = self::index()->find(Catalog::Rule, $code);
        self::assertCount(1, $found, $code);

        return implode("\n", array_map(static fn(PageLine $line): string => $line->text, $found[0]->article->text->lines()));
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
