<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Baseline\Document\BaselineFormatVersion;
use Qualimetrix\Analysis\ProjectManifest\Contract\ManifestSnapshotControlInterface;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Application\ConsoleDiagnostics;
use Qualimetrix\Infrastructure\Console\Baseline\ChannelRename\BaselineRenameChannelsCommand;
use Qualimetrix\Infrastructure\Console\Baseline\ChannelRename\ChannelRenameReporter;
use Qualimetrix\Infrastructure\Console\Baseline\Explanation\BaselineExplainCommand;
use Qualimetrix\Infrastructure\Console\Directives\DirectiveAuditPresenter;
use Qualimetrix\Infrastructure\Console\Directives\DirectivesCommand;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\Views\SnapshotAssignmentCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterRegistryInterface;
use Qualimetrix\Reporting\ReportBuilder;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The commands that answer in JSON outside `check` carry the same
 * `meta` block `check --format=json` does, so a reader that found the block
 * in one document finds it, spelled the same, in every other.
 *
 * Compared against the `json` formatter's own output rather than against a
 * key list written here: a list in this file would agree with itself after
 * `json` grew a key and the commands did not.
 */
#[CoversClass(DirectiveAuditPresenter::class)]
#[CoversClass(ChannelRenameReporter::class)]
#[CoversClass(SnapshotAssignmentCommand::class)]
final class JsonDocumentMetaParityTest extends TestCase
{
    /** Keys whose value is a fact about the run, not about the product. */
    private const array RUN_SPECIFIC_KEYS = ['timestamp'];

    private string $tempDir;
    private string $originalWorkingDirectory;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/qmx-json-meta-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir . '/src', 0o755, true);
        file_put_contents($this->tempDir . '/src/Thing.php', "<?php\n\nnamespace App\\Service;\n\nfinal class Thing {}\n");
        $workingDirectory = getcwd();
        if ($workingDirectory === false || !chdir($this->tempDir)) {
            throw new RuntimeException('Cannot enter the fixture working directory');
        }
        $this->originalWorkingDirectory = $workingDirectory;

    }

    protected function tearDown(): void
    {
        if (!chdir($this->originalWorkingDirectory)) {
            throw new RuntimeException('Cannot restore the working directory');
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            \assert($entry instanceof SplFileInfo);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->tempDir);
    }

    #[Test]
    public function itPublishesTheDocumentationAddressesInTheJsonFormatsMeta(): void
    {
        $meta = self::jsonFormatMeta();

        self::assertSame(['version', 'package', 'timestamp', 'docs', 'llmsTxt'], array_keys($meta));
        self::assertSame(ProductIdentity::docsUrl(), $meta['docs']);
        self::assertSame(ProductIdentity::llmsTxtUrl(), $meta['llmsTxt']);
    }

    /**
     * @param 'directives'|'assignment'|'rename-channels'|'explain' $command
     */
    #[Test]
    #[DataProvider('provideCommands')]
    public function itCarriesTheJsonFormatsMetaKeyForKey(string $command): void
    {
        $document = $this->documentOf($command);

        self::assertArrayHasKey('meta', $document, 'meta leads the document');
        self::assertSame('meta', array_key_first($document));

        $meta = $document['meta'];
        self::assertIsArray($meta);
        $reference = self::jsonFormatMeta();

        self::assertSame(array_keys($reference), array_keys($meta));

        foreach ($reference as $key => $value) {
            if (\in_array($key, self::RUN_SPECIFIC_KEYS, true)) {
                continue;
            }

            self::assertSame($value, $meta[$key], \sprintf('meta.%s', $key));
        }

        self::assertIsString($meta['timestamp']);
        self::assertNotFalse(
            DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $meta['timestamp']),
            'timestamp is written in the same format as the json formatter writes it',
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideCommands(): iterable
    {
        yield 'directives' => ['directives'];
        yield 'snapshot:views:assignment' => ['assignment'];
        yield 'baseline:explain' => ['explain'];
        yield 'baseline:rename-channels' => ['rename-channels'];
    }

    /**
     * @return array<string, mixed>
     */
    private static function jsonFormatMeta(): array
    {
        $registry = (new ContainerFactory())->create()->get(FormatterRegistryInterface::class);
        \assert($registry instanceof FormatterRegistryInterface);

        $document = json_decode(
            $registry->get('json')->format(ReportBuilder::create()->build(), new FormatterContext())->body,
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );
        \assert(\is_array($document) && \is_array($document['meta']));

        /** @var array<string, mixed> */
        return $document['meta'];
    }

    /** @param 'directives'|'assignment'|'rename-channels'|'explain' $command */
    #[Test]
    #[DataProvider('provideCommands')]
    public function itNeverAppendsAnEnvelopeAfterAPartialJsonWrite(string $command): void
    {
        [$class, $input] = $this->fixture($command);
        $diagnostics = ConsoleDiagnostics::fresh();
        $instance = self::command($class, $diagnostics);
        $output = new class extends BufferedOutput {
            public bool $failed = false;

            protected function doWrite(string $message, bool $newline): void
            {
                if (!$this->failed && str_contains($message, '"meta"')) {
                    $this->failed = true;
                    parent::doWrite(substr($message, 0, 1), false);

                    throw new InvalidArgumentException('Writer failed after the first byte.');
                }
                parent::doWrite($message, $newline);
            }
        };

        // Layer assignment lets the application handle delivery failures.
        // The other commands catch them even when run standalone.
        if ($command === 'assignment') {
            $presenter = $diagnostics->refusalPresenter;
            $presenter->beginInvocation();
            try {
                $exit = $instance->run(new ArrayInput($input), $output);
            } catch (InvalidArgumentException $failure) {
                $exit = $presenter->fallbackRefusal($output, 'json', $failure);
            } finally {
                $presenter->endInvocation();
            }
        } else {
            $exit = $instance->run(new ArrayInput($input), $output);
        }

        self::assertTrue($output->failed);
        self::assertSame('{', $output->fetch());
        self::assertSame(5, $exit);
        $next = new BufferedOutput();
        $instance->run(new ArrayInput([...$input, '--format' => 'sarif']), $next);
        self::assertStringContainsString('"exit_code"', $next->fetch());
    }

    /**
     * @param 'directives'|'assignment'|'rename-channels'|'explain' $command
     *
     * @return array{class-string<Command>, array<string, mixed>}
     */
    private function fixture(string $command): array
    {
        return match ($command) {
            'directives' => [DirectivesCommand::class, [
                'paths' => [$this->tempDir . '/src'],
                '--config' => $this->writeFile('qmx.yaml', "{}\n"),
                '--format' => 'json',
            ]],
            'assignment' => [SnapshotAssignmentCommand::class, [
                'class' => 'App\\Service\\Thing',
                '--config' => $this->writeFile('layers.yaml', \sprintf(
                    "paths: ['%s']\narchitecture:\n  layers:\n    - name: service\n      patterns: ['App\\Service\\**']\n"
                    . "  allow:\n    service: []\n  coverage: ignore\n",
                    $this->tempDir . '/src',
                )),
                '--format' => 'json',
            ]],
            'explain' => [BaselineExplainCommand::class, [
                'subject' => 'ns:App\Service',
                'paths' => ['src'],
                '--format' => 'json',
                '--workers' => '0',
                '--no-cache' => true,
            ]],
            'rename-channels' => [BaselineRenameChannelsCommand::class, [
                'baseline' => $this->writeFile('baseline.json', (string) json_encode([
                    'version' => BaselineFormatVersion::CURRENT,
                    'generated' => '2026-01-01T00:00:00+00:00',
                    'scope' => ['src'],
                    'exclusions' => ['patterns' => [], 'generated' => 'excluded'],
                    'entries' => ['class:App\\Foo' => [['channel' => 'alpha.one', 'count' => 1]]],
                ], \JSON_THROW_ON_ERROR)),
                'map' => $this->writeFile('map.tsv', "old\tnew\treason\nalpha.one\talpha.renamed\twhy\n"),
                '--format' => 'json',
            ]],
        };
    }

    /**
     * @param 'directives'|'assignment'|'rename-channels'|'explain' $command
     *
     * @return array<string, mixed>
     */
    private function documentOf(string $command): array
    {
        [$class, $input] = $this->fixture($command);
        $tester = $this->execute($class, $input);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay() . $tester->getErrorOutput());

        $document = json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        /** @var array<string, mixed> */
        return $document;
    }

    /**
     * @param class-string<Command> $class
     * @param array<string, mixed> $input
     */
    private function execute(string $class, array $input): CommandTester
    {
        $command = self::command($class, ConsoleDiagnostics::fresh());

        $tester = new CommandTester($command);
        $tester->execute($input, ['capture_stderr_separately' => true]);

        return $tester;
    }

    /** @param class-string<Command> $class */
    private static function command(string $class, ConsoleDiagnostics $diagnostics): Command
    {
        $container = (new ContainerFactory())->create($diagnostics);
        $manifest = $container->get(ManifestSnapshotControlInterface::class);
        self::assertInstanceOf(ManifestSnapshotControlInterface::class, $manifest);
        $manifest->beginInvocation();
        $command = $container->get($class);
        self::assertInstanceOf($class, $command);

        return $command;
    }

    private function writeFile(string $name, string $content): string
    {
        $path = $this->tempDir . '/' . $name;
        file_put_contents($path, $content);

        return $path;
    }
}
