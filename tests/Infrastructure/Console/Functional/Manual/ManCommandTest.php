<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Manual;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Manual\ArticlePrinter;
use Qualimetrix\Infrastructure\Console\Manual\ManCommand;
use Qualimetrix\Infrastructure\Console\Manual\ManualCommandLine;
use Qualimetrix\Infrastructure\Console\Manual\ManualDesk;
use Qualimetrix\Infrastructure\Console\Manual\NoAnswer;
use Qualimetrix\Manual\Address\ManualIndex;
use Qualimetrix\Manual\ManualLibrary;
use Qualimetrix\Manual\ManualUnavailable;
use Qualimetrix\Manual\Rendering\CompactRenderer;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

/** Asks the published manual, so an answer here is what a user reads. */
#[CoversClass(ManCommand::class)]
#[CoversClass(ManualDesk::class)]
#[CoversClass(NoAnswer::class)]
#[CoversClass(ArticlePrinter::class)]
#[CoversClass(ManualCommandLine::class)]
final class ManCommandTest extends TestCase
{
    /** @param list<string> $contained */
    #[Test]
    #[DataProvider('provideQuestions')]
    public function itAnswers(string $words, array $contained): void
    {
        $answer = self::ask($words);

        foreach ($contained as $text) {
            self::assertStringContainsString($text, $answer);
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideQuestions(): iterable
    {
        yield 'nothing' => ['', ['# Qualimetrix manual', '`qmx man rule` (', '`qmx man guide capabilities`']];
        yield 'a catalog' => ['rule', ["- `complexity`: Complexity Rules\n- `complexity.ccn`: Cyclomatic Complexity\n"]];
        yield 'a catalog that is also an entry' => ['format', ['- `sarif`: sarif', '`qmx man config format`']];
        yield 'a rule' => ['coupling.cbo', ['## CBO', '### What it measures', '| Error | >= 20 | Error |', 'qmx man rule coupling.cbo configuration', '--full`']];
        yield 'a rule in its catalog' => ['rule complexity.ccn', ['## Cyclomatic Complexity']];
        yield 'a group lists its rules' => ['rule complexity', ['# Complexity Rules', '`qmx man rule complexity.npath`']];
        yield 'a name in two catalogs' => ['architecture', ['`qmx man rule architecture`', '`qmx man config architecture`']];
        yield 'a name in two catalogs with a section' => ['rules options', ['`qmx man config rules options`', '`qmx man command rules options`']];
        yield 'a section' => ['rule coupling.cbo thresholds', ['### Thresholds']];
        yield 'a section without a catalog' => ['coupling.cbo thresholds', ['### Thresholds']];
        yield 'a metric of the project' => ['computed.risk', ['cannot tell whether `computed.risk` exists', '# Health Scores', '`qmx man rule computed --full`']];
        yield 'names of one article in a catalog' => ['rule', ["- `architecture.layer-overlap`, `architecture.potential-shadow`: Potential-shadow diagnostic\n", '`qmx man rule architecture`']];
        yield 'a deeper key' => ['config architecture.layers.name', ['`architecture.layers.name` has no entry of its own', 'above it is `architecture.layers`:', '# Layers', 'layer-templates`']];
        yield 'a deeper key without the catalog' => ['architecture.layers[0].name', ['above it is `architecture.layers`:']];
        yield 'the end of a key' => ['exposes', ["`exposes` is described under `architecture.layers.exposes`:\n\n## Public surfaces"]];
        yield 'a longer end of a key' => ['layers.pending', ['is described under `architecture.layers.pending`:']];
        yield 'a key below a name of the project' => ['architecture.views.contexts.refines', ['## Containment']];
        yield 'a key of a list element' => ['config architecture.allow.domain[1].relations', ['(`relations:`)']];
        yield 'an end of a key with an element' => ['layers[0].pending', ['is described under `architecture.layers.pending`:']];
        yield 'an end of a key with a name of the project' => ['views.contexts.refines', ['## Containment']];
        yield 'a key inside a view' => ['architecture.views.contexts.layers[0].pending', ['is described under `architecture.layers.pending`; it means the same inside a view:']];
        yield 'an unknown key of a layer inside a view' => ['architecture.views.contexts.layers[0].bogus', ['`architecture.layers[0].bogus` has no entry of its own, and the manual cannot tell whether the key exists']];
        yield 'an unknown key that begins like a known one' => ['architecture.views.contexts.coverage-gap', ['cannot tell whether the key exists. The nearest key above it is `architecture.views`:']];
        yield 'a key that a view does not take' => ['architecture.views.contexts.entry_points', ['above it is `architecture.views`:']];
        yield 'an unknown key inside a view' => ['architecture.views.contexts.zzz', ['above it is `architecture.views`:']];
        yield 'a key and the end of another' => ['exclude', ["Another key ends with `exclude`: `qmx man config architecture.layers.exclude`.\n\n### Exclude"]];
        yield 'a section that is an option' => ['guide cli-options include-autoload-dev', ['### `--include-autoload-dev`']];
        yield 'a section with entries inside' => ['guide cli-options other-commands', ['### architecture:test-policy', '`qmx man command directives`']];
        yield 'a section with entries inside, whole' => ['guide cli-options other-commands --full', ['### architecture:test-policy', '### directives', '### hook:install']];
        yield 'options of a command' => ['command check', ['qmx man guide cli-options output-options']];
        yield 'an inline tag' => ['@qmx-ignore', ['## Inline suppression']];
        yield 'a finding code without a rule of its own' => ['architecture.cycle-edge', ['`architecture.cycle-edge`']];
        yield 'a metric' => ['size.lloc', ['## Size', '| `size.lloc` |']];
        yield 'an aggregate of a metric' => ['size.lloc.sum', ['`size.lloc.sum` has no entry of its own; the entry of `size.lloc`:', '## Size']];
        yield 'an aggregate of a metric with a rule' => ['complexity.ccn.avg', ['the entry of `complexity.ccn`:', '## Cyclomatic Complexity']];
        yield 'a rule among the metrics' => ['metric complexity.ccn', ['The catalog `metric` has no `complexity.ccn`; this is the rule entry of that name:', '## Cyclomatic Complexity']];
        yield 'an option' => ['--fail-on', ["`--fail-on` is described in `qmx man guide cli-options`; `qmx <command> --help` shows whether a command accepts it.\n\n### `--fail-on`"]];
        yield 'an option with a value in its heading' => ['--baseline', ['### `--baseline=BASELINE`']];
        yield 'an option that shares its heading' => ['--remove-stale', ['`--record-exclusions` and `--remove-stale`']];
        yield 'an option in a table' => ['--depth', ['`--depth` is described in "Snapshot commands" (`qmx man command snapshot:create`)', '| `--depth=N` |']];
        yield 'an option of an entry without sections' => ['--sweep', ['`--sweep` is described in `qmx man command directives`', '### directives']];
        yield 'a shortcut flag of a rule' => ['--cyclomatic-warning', ['| `--cyclomatic-warning=N` | complexity.ccn |']];
        yield 'an option with a heading and another meaning elsewhere' => ['--group-by', ['### `--group-by`', 'Also described in: "Snapshot commands" (`qmx man command snapshot:create`)']];
        yield 'an option several commands describe' => ['--force', ["Several places describe `--force`:\n\n- `qmx man ", '`qmx man command hook:install`', 'baseline-lifecycle-commands`']];
        yield 'the map' => ['guide capabilities', ['# Qualimetrix']];
    }

    #[Test]
    public function itReadsThreeSpellingsAsOneName(): void
    {
        self::assertSame(self::ask('failOn'), self::ask('fail_on'));
        self::assertSame(self::ask('failOn'), self::ask('config fail-on'));
    }

    #[Test]
    public function itPrintsALongEntryWholeOnRequest(): void
    {
        $excerpt = self::ask('coupling.cbo');
        $whole = self::ask('coupling.cbo --full');

        self::assertStringNotContainsString('### Configuration', $excerpt);
        self::assertStringContainsString('### Configuration', $whole);
        self::assertStringNotContainsString('This is an excerpt', $whole);
        self::assertStringContainsString('## Cyclomatic Complexity', self::ask('rule complexity --full'), 'The entries inside are part of the whole text.');
        self::assertStringNotContainsString("\n## Cyclomatic Complexity", self::ask('rule complexity'));
    }

    #[Test]
    public function itKeepsTheRelatedEntriesInAnExcerpt(): void
    {
        $excerpt = self::ask('coupling.cbo');

        self::assertMatchesRegularExpression('/\*\*See also:\*\*\n\n- \[`coupling\.ce`\]\(qmx man rule coupling\.ce\) — .+\n(?:- .+\n)*\nThis is an excerpt/', $excerpt);
        self::assertSame(1, substr_count(self::ask('coupling.cbo --full'), '**See also:**'));
    }

    /** @param list<string> $contained */
    #[Test]
    #[DataProvider('provideMisses')]
    public function itRefusesInsteadOfOpeningASimilarEntry(string $words, array $contained): void
    {
        try {
            self::ask($words);
        } catch (InvalidArgumentException $refusal) {
            foreach ($contained as $text) {
                self::assertStringContainsString($text, $refusal->getMessage());
            }

            return;
        }
        self::fail('The manual answered.');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function provideMisses(): iterable
    {
        yield 'a typo' => ['coupling.cbx', ['no entry `coupling.cbx`', "Close entries:\n  qmx man rule coupling.cbo\n"]];
        yield 'a typo in a catalog' => ['rule complexity.cnn', ["no rule `complexity.cnn`. Close entries:\n  qmx man rule complexity.ccn\n"]];
        yield 'an unknown health score' => ['health.unknown', ['no entry `health.unknown`', 'qmx man rule health.']];
        yield 'a name of another catalog' => ['guide failOn', ['no guide `failOn`']];
        yield 'an option described in the text' => ['cache-dir', ["Close entries:\n  qmx man --cache-dir\n  qmx man guide cli-options cache-dir\n"]];
        yield 'a word of a heading' => ['templates', ["Close entries:\n  qmx man config architecture.layers layer-templates\n"]];
        yield 'two words of a heading' => ['layer template', ["no entry `layer`. Close entries:\n  qmx man config architecture.layers layer-templates"]];
        yield 'two words, one of them the end of a key' => ['pending layer', ['no entry `pending`', 'qmx man rule architecture.pending-layer-matched']];
        yield 'a typo before a section' => ['complexity.cnn thresholds', ["Close entries:\n  qmx man rule complexity.ccn\n"]];
        yield 'a word that is a placeholder in addresses' => ['name', ['no entry `name`']];
        yield 'an unknown key below a root key' => ['architecture.zzz', ['no entry `architecture.zzz`']];
        yield 'a short word' => ['CI', ["Close entries:\n  qmx man guide other-ci\n"]];
        yield 'an option that no command has' => ['--nothing', ['describes no option `--nothing`', 'qmx <command> --help']];
        yield 'an option among the rules' => ['rule --fail-on', ['no rule `--fail-on`']];
        yield 'an option with a section' => ['--fail-on usage', ['An option has no sections: qmx man --fail-on']];
        yield 'a suffix after a group' => ['size.max', ['no entry `size.max`']];
        yield 'a suffix after a key' => ['cache.max', ['no entry `cache.max`']];
        yield 'an aggregate among the rules' => ['rule complexity.ccn.avg', ['no rule `complexity.ccn.avg`']];
        yield 'nothing close' => ['zzqqxx', ['no entry `zzqqxx`. Everything it has: qmx man']];
        yield 'an unknown section' => ['coupling.cbo nothing', ['`coupling.cbo` has no section `nothing`', '  qmx man rule coupling.cbo thresholds']];
        yield 'too many words' => ['rule coupling.cbo thresholds more', ['Too many words', 'qmx man [<catalog>] <name> [<section>]']];
        yield 'too many words without a catalog' => ['coupling.cbo thresholds more', ['Too many words']];
    }

    #[Test]
    public function itTurnsLinksIntoCommands(): void
    {
        self::assertStringContainsString('[`coupling.ce`](qmx man rule coupling.ce)', self::ask('coupling.cbo'));
        self::assertStringNotContainsString('.md)', self::ask('guide capabilities --full'));
    }

    #[Test]
    public function itNamesTheDirectoryItCannotRead(): void
    {
        $this->expectException(ManualUnavailable::class);
        $this->expectExceptionMessage('Cannot read the manual in "/nonexistent": "llms.txt" is missing or not readable');

        self::ask('failOn', '/nonexistent');
    }

    /** The one test of the whole door: exit codes, streams and independence from the project. */
    #[Test]
    public function itAnswersInAProjectWithABrokenConfiguration(): void
    {
        $directory = sys_get_temp_dir() . '/qmx-man-' . bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory . '/qmx.yaml', "rules: [\n");
        chmod($directory, 0o555);
        try {
            $answer = self::process($directory, 'man', 'complexity.ccn', '-q');
            self::assertSame([0, ''], [$answer->getExitCode(), $answer->getErrorOutput()]);
            self::assertStringContainsString('**Rule ID:** `complexity.ccn`', $answer->getOutput());

            $option = self::process('/', 'man', '--fail-on=error', '-d', $directory, '-q');
            self::assertSame([0, ''], [$option->getExitCode(), $option->getErrorOutput()]);
            self::assertStringContainsString('### `--fail-on`', $option->getOutput());

            $miss = self::process($directory, 'man', 'complexity.cnn');
            self::assertSame([3, ''], [$miss->getExitCode(), $miss->getOutput()]);
            self::assertStringContainsString('qmx man rule complexity.ccn', $miss->getErrorOutput());
        } finally {
            chmod($directory, 0o755);
            unlink($directory . '/qmx.yaml');
            rmdir($directory);
        }
    }

    #[Test]
    public function itDescribesAnOptionThatEveryCommandAccepts(): void
    {
        self::assertStringContainsString('`--quiet` is described in', self::process(sys_get_temp_dir(), 'man', '--', '--quiet')->getOutput());
    }

    /** @param list<string> $arguments */
    #[Test]
    #[DataProvider('provideCommandLines')]
    public function itTellsItsOwnOptionsFromThoseItIsAskedAbout(array $arguments, int $exitCode, string $contained): void
    {
        $process = self::process(\dirname(__DIR__, 5), ...$arguments);

        self::assertSame($exitCode, $process->getExitCode());
        self::assertStringContainsString($contained, $process->getOutput() . $process->getErrorOutput());
    }

    /** @return iterable<string, array{list<string>, int, string}> */
    public static function provideCommandLines(): iterable
    {
        yield 'a set of short options with a value' => [['man', '-nd', '/', 'complexity.ccn'], 0, '## Cyclomatic Complexity'];
        yield 'a value attached to its option' => [['man', '-nd/', 'complexity.ccn'], 0, '## Cyclomatic Complexity'];
        yield 'a global option before the command' => [['-d', '/', 'man', '--workers'], 0, '### `--workers`'];
        yield 'an unknown option before the command' => [['--fail-on', 'man', 'complexity.ccn'], 3, 'The "--fail-on" option does not exist'];
        yield 'an option of its own as a question' => [['man', '--', '--full'], 0, '| `--full` | Print a long entry whole |'];
        yield 'help' => [['man', '--help'], 0, 'man [options]'];
    }

    private static function ask(string $words, ?string $directory = null): string
    {
        $index = new ManualIndex(new ManualLibrary($directory ?? \dirname(__DIR__, 5) . '/manual'));
        $desk = new ManualDesk($index, new ArticlePrinter(new CompactRenderer(new ManualCommandLine($index))));
        $parts = $words === '' ? [] : explode(' ', $words);
        $full = \in_array('--full', $parts, true);

        $tester = new CommandTester(new ManCommand($desk));
        self::assertSame(0, $tester->execute(['words' => array_values(array_diff($parts, ['--full'])), '--full' => $full]));

        return $tester->getDisplay();
    }

    private static function process(string $directory, string ...$arguments): Process
    {
        $process = new Process([\PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', ...$arguments], $directory);
        $process->run();

        return $process;
    }
}
