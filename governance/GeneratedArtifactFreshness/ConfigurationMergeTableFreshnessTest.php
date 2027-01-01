<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\GeneratedArtifactFreshness;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Subprocess\ChildProcess;
use RuntimeException;

require_once \dirname(__DIR__, 2) . '/scripts/subprocess/ChildProcess.php';

/**
 * The table of how each configuration key combines across layers is generated
 * into the configuration page, English and Russian, from the section
 * declarations the document engine composes against
 * (`scripts/generate-configuration-merge-table.php`).
 */
final class ConfigurationMergeTableFreshnessTest extends TestCase
{
    private const string GENERATOR = 'scripts/generate-configuration-merge-table.php';

    /** @var list<string> */
    private const array PAGES = [
        'manual/getting-started/configuration.md',
        'manual/getting-started/configuration.ru.md',
    ];

    private ?string $scratch = null;

    #[Test]
    public function itDistinguishesRequiredRootEntriesFromReplaceableLists(): void
    {
        foreach (self::PAGES as $page) {
            $content = file_get_contents($this->root() . '/' . $page);
            self::assertIsString($content);
            $ru = str_ends_with($page, '.ru.md');
            foreach (['architecture', 'architecture.views.<name>'] as $view) {
                foreach (['required_roots.<name>', 'required_root_exceptions.<name>', 'forbid_reach'] as $field) {
                    $key = $view . '.' . $field;
                    $line = array_find(explode("\n", $content), static fn(string $line): bool => str_starts_with($line, '| `' . $key . '`'));
                    self::assertNotNull($line, $key);
                    [, , , $merge, $tilde, $empty] = array_map(trim(...), explode('|', $line));
                    if ($field === 'forbid_reach') {
                        self::assertStringStartsWith($ru ? 'Не записано' : 'Not written', $tilde);
                        self::assertStringStartsWith($ru ? 'Заменяет' : 'Replaces', $empty);
                        continue;
                    }
                    self::assertStringNotContainsString($ru ? 'пустой список' : 'empty list', $merge);
                    foreach ([$tilde, $empty] as $cell) {
                        self::assertStringStartsWith($ru ? 'Отказ' : 'Refused', $cell, $key);
                    }
                }
            }
        }
    }

    protected function tearDown(): void
    {
        if ($this->scratch !== null) {
            foreach (self::PAGES as $page) {
                @unlink($this->scratch . '/' . $page);
            }

            @rmdir($this->scratch . '/manual/getting-started');
            @rmdir($this->scratch . '/manual');
            @rmdir($this->scratch);
        }
    }

    /**
     * A list item's keys are declared like any other and their `~` means
     * something else there — nothing lower to fall back to — so the table
     * describes them too, in both languages, down to a nested map's keys.
     */
    #[Test]
    public function itDescribesTheKeysInsideAListItem(): void
    {
        $scratch = $this->scratchCopy();
        [$written, $writeOutput] = $this->generator('--root=' . $scratch);
        self::assertSame(0, $written, $writeOutput);

        foreach (self::PAGES as $page) {
            $content = file_get_contents($scratch . '/' . $page);
            self::assertIsString($content);

            foreach (['architecture.layers[].pending', 'architecture.layers[].exclude.patterns'] as $key) {
                self::assertMatchesRegularExpression('/^\| `' . preg_quote($key, '/') . '` +\|/m', $content, $page . ' has no row for ' . $key);
            }
        }
    }

    private function scratchCopy(): string
    {
        $this->scratch = sys_get_temp_dir() . '/qmx-merge-table-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->scratch . '/manual/getting-started', 0o777, true));

        foreach (self::PAGES as $page) {
            self::assertTrue(copy($this->root() . '/' . $page, $this->scratch . '/' . $page));
        }

        return $this->scratch;
    }

    /** @return array{int, string} */
    private function generator(string ...$arguments): array
    {
        try {
            $result = ChildProcess::run([\PHP_BINARY, $this->root() . '/' . self::GENERATOR, ...array_values($arguments)], $this->root());
        } catch (RuntimeException $exception) {
            self::fail($exception->getMessage());
        }

        return [$result['exitCode'], $result['stdout'] . $result['stderr']];
    }

    private function root(): string
    {
        $root = realpath(__DIR__ . '/../..');
        self::assertIsString($root);

        return $root;
    }
}
