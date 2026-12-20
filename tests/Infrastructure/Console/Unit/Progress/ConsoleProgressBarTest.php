<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\Progress;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Progress\ConsoleProgressBar;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Subprocess\ChildProcess;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

require_once \dirname(__DIR__, 5) . '/scripts/subprocess/ChildProcess.php';

final class ConsoleProgressBarTest extends TestCase
{
    #[Test]
    public function itSkipsProgressBarForFewFiles(): void
    {
        $section = self::section();
        $reporter = new ConsoleProgressBar($section, minFilesForProgress: 10);

        // Should not create progress bar for 5 files
        $reporter->start(5);
        $reporter->advance();
        $reporter->setMessage('test');
        $reporter->finish();

        self::assertSame('', self::contentOf($section));
    }

    #[Test]
    public function itDrawsInTheSectionItWasGiven(): void
    {
        $section = self::section();
        $reporter = new ConsoleProgressBar($section);

        $reporter->start(100);
        $reporter->advance();
        $reporter->finish();

        self::assertStringContainsString('0/100', self::contentOf($section));
    }

    #[Test]
    public function itSilencesRetainedProgressAndRedrawsAfterReset(): void
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        $output = new ConsoleOutput();
        $output->setErrorOutput(new StreamOutput($stream, decorated: true));
        $errors = new ErrorStream();
        $section = $errors->progressSection($output);
        self::assertNotNull($section);
        $bar = new ProgressBar($section, 10);
        $bar->start();
        $before = self::contentOf($section);
        self::assertNotSame('', $before);

        $errors->reset();
        $section->setVerbosity(OutputInterface::VERBOSITY_NORMAL);
        $section->setFormatter(new OutputFormatter(true));
        self::assertFalse($section->isDecorated());
        $bar->finish();
        $bar->clear();
        $section->setMaxHeight(1);
        $section->overwrite('stale');
        $section->clear();
        $section->writeln('stale');

        self::assertSame($before, self::contentOf($section));
    }

    #[Test]
    public function itSilencesInheritedProgressOnlyInTheForkedChild(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('Fork is unavailable on this host.');
        }

        $script = <<<'PHP'
require $argv[1];
$stream = fopen('php://memory', 'w+b');
$output = new \Symfony\Component\Console\Output\ConsoleOutput();
$output->setErrorOutput(new \Symfony\Component\Console\Output\StreamOutput($stream, decorated: true));
$errors = new \Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream();
$section = $errors->progressSection($output);
$bar = new \Symfony\Component\Console\Helper\ProgressBar($section, 10);
$bar->start();
$before = ftell($stream);
$pid = pcntl_fork();
if ($pid === -1) {
    exit(1);
}
if ($pid === 0) {
    $bar->clear();
    $bar->finish();
    $section->setMaxHeight(1);
    exit(ftell($stream) === $before ? 0 : 2);
}
if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
    exit(3);
}
$bar->finish();
exit($before > 0 && ftell($stream) > $before ? 0 : 4);
PHP;
        $run = ChildProcess::run([\PHP_BINARY, '-r', $script, \dirname(__DIR__, 5) . '/vendor/autoload.php']);
        self::assertSame(0, $run['exitCode'], $run['stderr']);
    }

    #[Test]
    public function itHandlesAdvanceBeforeStart(): void
    {
        self::expectNotToPerformAssertions();

        $reporter = new ConsoleProgressBar(self::section());

        // Should not throw when advancing before start
        $reporter->advance();
        $reporter->setMessage('test');
        $reporter->finish();
    }

    #[Test]
    public function itCanBeFinishedMultipleTimes(): void
    {
        self::expectNotToPerformAssertions();

        $reporter = new ConsoleProgressBar(self::section());

        $reporter->start(5); // Too few files, progress bar not created
        $reporter->finish();
        $reporter->finish(); // Should not throw
    }

    private static function section(): ConsoleSectionOutput
    {
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Cannot open an in-memory stream');
        }
        $sections = [];

        return new ConsoleSectionOutput(
            $stream,
            $sections,
            OutputInterface::VERBOSITY_NORMAL,
            true,
            new OutputFormatter(true),
        );
    }

    private static function contentOf(ConsoleSectionOutput $section): string
    {
        $stream = $section->getStream();
        rewind($stream);

        return (string) stream_get_contents($stream);
    }
}
