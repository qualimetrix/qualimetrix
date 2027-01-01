<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Functional\Check;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Run\Contract\Collection\CollectionOrchestratorInterface;
use Qualimetrix\Analysis\Run\Contract\Progress\ProgressReporterInterface;
use Qualimetrix\Infrastructure\Console\Check\CheckCommand;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(CheckCommand::class)]
final class RequiredRootsTest extends TestCase
{
    private const string CONFIG = <<<'YAML'
        paths: [src]
        architecture:
          views:
            modules:
              layers:
                - {name: billing, patterns: ['App\Billing\**']}
                - {name: orders, patterns: ['App\Orders\**']}
              required_roots:
                src/Billing: [billing]
                src/Orders: [orders]
        YAML;
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/qmx-required-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Billing', 0o700, true);
        mkdir($this->root . '/src/Orders', 0o700);
        file_put_contents($this->root . '/qmx.yaml', self::CONFIG);
        file_put_contents($this->root . '/src/Billing/Invoice.php', '<?php namespace App\Billing; class Invoice {}');
        file_put_contents($this->root . '/src/Orders/Order.php', '<?php namespace App\Orders; class Order {}');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function itPreservesAnIndependentBreachAfterTemplateReplayFailsInEitherOrder(): void
    {
        file_put_contents($this->root . '/src/Orders/Order.php', '<?php namespace Orders; class O {}');
        file_put_contents($this->root . '/src/Billing/Invoice.php', '<?php namespace Orders; class O implements \Trusted {}');
        file_put_contents($this->root . '/src/Base.php', '<?php namespace { interface Trusted {} } namespace Billing { class B {} }');
        $template = <<<'YAML'
                disputes:
                  layers:
                    - {name: 'region-{m}', patterns: ['{m}\**'], exclude: {implements: ['\Trusted']}}
                    - {name: other, patterns: ['**']}
                  required_roots: {src/Orders: [other]}
            YAML;
        $static = <<<'YAML'
                static:
                  layers:
                    - {name: other, patterns: ['Billing']}
                  required_roots: {src/Orders: [other]}
            YAML;
        $references = [];
        foreach (["$template\n$static", "$static\n$template"] as $views) {
            file_put_contents($this->root . '/qmx.yaml', "paths: [src]\narchitecture:\n  max_expanded_layers: 1\n  views:\n$views\n");
            foreach ([$this->check(2), $this->check(4, '--strict-policy')] as $report) {
                self::assertSame(1, $report['policy']['evaluated']);
                self::assertSame(1, $report['policy']['unjudged']);
                $breaches = array_merge(...array_column($report['policy']['obligations'], 'breaches'));
                self::assertCount(1, $breaches);
                $references[] = $breaches[0]['reference'];
            }
        }
        self::assertCount(1, array_unique($references));
    }

    #[Test]
    #[TestWith(["{name: trusted, implements: ['\\Trusted']}", "exclude: {implements: ['\\Trusted']}"])]
    #[TestWith(["{name: negative, patterns: ['App\\Billing'], exclude: {implements: ['\\Trusted']}}", "implements: ['\\Trusted'], match: all"])]
    public function itRejectsEveryPossibleOwnerWhenTemplateAndStaticTestsAreComplementary(string $first, string $conditions): void
    {
        file_put_contents($this->root . '/src/Billing/Invoice.php', '<?php namespace App\Billing; class Invoice extends \Missing {}');
        $config = <<<YAML
            paths: [src]
            architecture:
              layers:
                - $first
                - {name: 'region-{m}', patterns: ['App\\{m}\\**'], $conditions}
                - {name: orders, patterns: ['App']}
              required_roots: {src/Billing: [orders]}
            YAML;
        file_put_contents($this->root . '/qmx.yaml', $config);
        $report = $this->check(2, '--strict-policy');
        self::assertSame(1, $report['policy']['evaluated']);
        self::assertCount(1, $report['policy']['obligations'][0]['breaches']);
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['class BAD {}'])]
    public function itCannotCertifyAClassThroughATemporarilyReplacedParentOutsideItsRoot(string $sibling): void
    {
        $parent = $this->root . '/src/Orders/Order.php';
        file_put_contents($parent, '<?php interface Trusted {} class Base {}');
        file_put_contents($this->root . '/src/Billing/Invoice.php', '<?php class X extends Base {} ' . $sibling);
        file_put_contents($this->root . '/qmx.yaml', <<<'YAML'
            paths: [src]
            architecture:
              layers:
                - {name: forbidden, patterns: ['class(BAD)']}
                - {name: trusted, implements: ['\Trusted']}
                - {name: other, patterns: ['**']}
              required_roots: {src/Billing: [trusted]}
            YAML);
        $stable = $this->check(2, '--strict-policy');
        self::assertSame(1, $stable['policy']['evaluated']);
        self::assertCount($sibling === '' ? 1 : 2, $stable['policy']['obligations'][0]['breaches']);
        $progress = self::createMock(ProgressReporterInterface::class);
        $progress->expects(self::once())->method('start')->willReturnCallback(static function () use ($parent): void {
            rename($parent, $parent . '.saved');
            file_put_contents($parent, '<?php interface Trusted {} class Base implements Trusted {}');
        });
        $progress->expects(self::once())->method('finish')->willReturnCallback(static function () use ($parent): void {
            unlink($parent);
            rename($parent . '.saved', $parent);
        });
        $before = getcwd();
        self::assertNotFalse($before);
        try {
            chdir($this->root);
            $container = (new ContainerFactory())->configure();
            $container->findDefinition(CollectionOrchestratorInterface::class)->setArgument(3, $progress);
            $container->compile();
            $command = $container->get(CheckCommand::class);
            self::assertInstanceOf(CheckCommand::class, $command);
            $tester = new CommandTester($command);
            $status = $tester->execute([
                '--strict-policy' => true, '--format' => 'json', '--fail-on' => 'none',
                '--workers' => '0', '--no-cache' => true, '--no-progress' => true,
            ], ['capture_stderr_separately' => true]);
            $report = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(4, $status, $tester->getErrorOutput());
            self::assertSame(1, $report['policy']['unjudged']);
            $breaches = $report['policy']['obligations'][0]['breaches'];
            self::assertCount($sibling === '' ? 0 : 1, $breaches);
            if ($sibling !== '') {
                self::assertStringContainsString('BAD', $breaches[0]['message']);
            }
        } finally {
            chdir($before);
        }
    }

    #[Test]
    public function itEscapesUnjudgedExceptionPathsInEveryTextLineAndKeepsJsonIdentity(): void
    {
        $file = "src/Billing/gone\u{202E}abc\u{2028}def.php";
        $encoded = 'src/Billing/gone%E2%80%AEabc%E2%80%A8def.php';
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src"}}}');
        file_put_contents($this->root . '/qmx.yaml', self::CONFIG . "\n      required_root_exceptions:\n        " . json_encode($file, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES) . ": reason\n");
        symlink('missing', $this->root . '/src/Billing/broken');
        $report = $this->check(4, '--strict-policy');
        self::assertSame($file, $report['policy']['obligations'][0]['evidence'][0]['file']);
        foreach ([[], ['-v']] as $verbosity) {
            $process = new Process([
                \PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', '--format=text', '--strict-policy',
                '--workers=0', '--no-cache', '--no-progress', '--no-ansi', ...$verbosity,
            ], $this->root);
            self::assertSame(4, $process->run());
            $text = $process->getOutput();
            self::assertStringContainsString('Values not judged:', $text);
            self::assertStringContainsString($encoded, $text);
            self::assertStringNotContainsString("\u{202E}", $text);
            self::assertStringNotContainsString("\u{2028}", $text);
            if ($verbosity !== []) {
                self::assertStringContainsString('gate exception-status', $text);
            }
        }
    }

    #[Test]
    public function itDoesNotInventLocalRootsWhenTheProjectDisablesTheProducer(): void
    {
        file_put_contents($this->root . '/qmx.yaml', self::CONFIG . "\nrules:\n  architecture.layer-declaration: {enabled: false}\n");
        $policy = $this->check(0)['policy'];
        self::assertSame([false, false], array_column($policy['obligations'], 'local'));
        self::assertSame(2, $policy['skipped']);
        $this->check(3, '--strict-policy');
    }

    #[Test]
    public function itDistinguishesWritersWithTheSameFilenameWithoutPublishingAbsolutePaths(): void
    {
        foreach (['first', 'second'] as $directory) {
            mkdir($this->root . '/' . $directory);
            file_put_contents($this->root . '/' . $directory . '/roots.yaml', "architecture:\n  views:\n    modules:\n      required_root_exceptions:\n        src/Billing/Invoice.php: $directory\n");
        }
        file_put_contents($this->root . '/qmx.yaml', "imports: [first/roots.yaml, second/roots.yaml]\n" . self::CONFIG);
        $report = $this->check(0, '--strict-policy');
        $evidence = $report['policy']['obligations'][0]['evidence'][0];
        self::assertSame('second', $evidence['reason']);
        foreach ([$evidence['source'], $report['violations'][0]['message']] as $text) {
            self::assertStringContainsString('second/roots.yaml', $text);
            self::assertStringNotContainsString($this->root, $text);
        }
    }

    #[Test]
    public function itJudgesPhysicalPlacementIndependentlyOfNamespaceAndDirectoryPresence(): void
    {
        $strict = '--strict-policy';
        self::assertSame(2, $this->check(0, $strict)['policy']['evaluated']);
        $billing = $this->root . '/src/Billing';
        $invoice = $this->root . '/src/Orders/Invoice.php';
        rename($billing . '/Invoice.php', $billing . '/Renamed.php');
        file_put_contents($billing . '/Functions.php', '<?php function helper() {}');
        $this->check(0, $strict);
        rename($billing . '/Renamed.php', $invoice);
        unlink($billing . '/Functions.php');
        $moved = $this->check(2, $strict, '--workers=2');
        self::assertSame(['architecture.required-root'], array_column($moved['violations'], 'channel'));
        self::assertStringStartsWith('View "modules": ', $moved['violations'][0]['message']);
        self::assertStringContainsString('src/Orders/Invoice.php', $moved['violations'][0]['message']);
        self::assertStringContainsString('billing', $moved['violations'][0]['message']);
        rmdir($billing);
        $missing = $this->check(2, $strict, '--format-opt=violations=1');
        self::assertCount(2, array_merge(...array_column($missing['policy']['obligations'], 'breaches')));
        $partial = $this->check(2, 'src/Orders');
        self::assertSame(2, $partial['policy']['unjudged']);
        self::assertContains('architecture.required-root', array_column($partial['violations'], 'channel'));
        $this->check(3, $strict, 'src/Orders');
    }

    #[Test]
    public function itReportsOnlyTheExactExemptionAndRetainsKnownBreachesBesideMissingEvidence(): void
    {
        $invoice = $this->root . '/src/Billing/Invoice.php';
        file_put_contents($invoice, "<?php\n// @generated\nnamespace App\\Billing; class Invoice {}");
        $strict = '--strict-policy';
        self::assertSame(['architecture.required-root'], array_column($this->check(2, $strict)['violations'], 'channel'));
        file_put_contents($this->root . '/qmx.yaml', self::CONFIG . "\n      required_root_exceptions:\n        src/Billing/Invoice.php: generated client\n");
        $active = $this->check(0, $strict);
        $exception = $active['policy']['obligations'][0]['evidence'][0];
        self::assertSame('active', $exception['status']);
        self::assertSame('generated client', $exception['reason']);
        self::assertSame('src/Billing/Invoice.php', $exception['file']);
        $local = $this->check(0, '--include-generated');
        self::assertSame([], $local['violations']);
        self::assertSame(2, $local['policy']['unjudged']);
        file_put_contents($invoice, '<?php namespace App\Billing; class Invoice {}');
        $stale = $this->check(0, $strict);
        self::assertSame(['architecture.stale-root-exception'], array_column($stale['violations'], 'channel'));
        self::assertSame('stale', $stale['policy']['obligations'][0]['evidence'][0]['status']);
        file_put_contents($this->root . '/src/Billing/Next.php', "<?php\n// @generated");
        file_put_contents($this->root . '/src/Orders/Bad.php', '<?php class');
        $mixed = $this->check(4, $strict);
        self::assertSame(['architecture.required-root'], array_column($mixed['violations'], 'channel'));
        self::assertStringContainsString('Next.php', $mixed['violations'][0]['message']);
        // The unreadable input could also change the canonical spelling of Invoice.
        self::assertSame(2, $mixed['policy']['unjudged']);
        self::assertStringContainsString('Invoice.php', implode(' ', $mixed['policy']['obligations'][0]['reasons']));
    }

    #[Test]
    public function itKeepsProjectOmissionsWhenLocalOptionsOnlyAddInputs(): void
    {
        file_put_contents($this->root . '/qmx.yaml', self::CONFIG . "\nexclude: [{exact: src/Billing/Invoice.php}]\n");
        foreach (['--include-generated', '--include-autoload-dev'] as $option) {
            $report = $this->check(2, $option);
            self::assertSame(2, $report['policy']['unjudged']);
            self::assertSame(['architecture.required-root'], array_column($report['violations'], 'channel'));
            self::assertStringContainsString('src/Billing/Invoice.php', $report['violations'][0]['message']);
        }
        file_put_contents($this->root . '/qmx.yaml', self::CONFIG);
        $local = $this->check(0, '--include-generated', '--exclude=exact:src/Billing/Invoice.php');
        self::assertSame(2, $local['policy']['unjudged']);
        self::assertSame([], $local['violations']);
        $this->check(0, '--include-generated', 'src/Orders');
    }

    #[Test]
    public function itInspectsRequiredFilesOutsideAutoloadAndBeforeAuthoredExclusions(): void
    {
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src"}}}');
        mkdir($this->root . '/extra');
        file_put_contents($this->root . '/extra/B.php', '<?php namespace App\Billing; class B {}');
        file_put_contents($this->root . '/qmx.yaml', self::CONFIG . "\n        extra: [billing]\nexclude: [{subtree: src/Billing}]\n");
        $report = $this->check(2, '--strict-policy');
        self::assertSame(3, $report['policy']['evaluated']);
        $messages = implode("\n", array_column($report['violations'], 'message'));
        self::assertStringContainsString('extra/B.php', $messages);
        self::assertStringContainsString('src/Billing/Invoice.php', $messages);
        $narrow = $this->check(0, 'src/Orders');
        self::assertSame(3, $narrow['policy']['unjudged']);
    }

    /** @return array<string, mixed> */
    private function check(int $exit, string ...$arguments): array
    {
        $process = new Process([
            \PHP_BINARY, \dirname(__DIR__, 5) . '/bin/qmx', 'check', '--format=json', '--fail-on=none',
            '--no-cache', '--no-progress', ...$arguments,
        ], $this->root);
        $process->run();
        $report = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($exit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return $report;
    }
}
