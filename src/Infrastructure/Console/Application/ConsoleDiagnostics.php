<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Application;

use Qualimetrix\Infrastructure\Cache\Contract\SnapshotLocation;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use Qualimetrix\Infrastructure\Console\Refusal\RefusalPresenter;
use Qualimetrix\Infrastructure\Console\RunTarget\ExplicitFiles;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargetSession;
use Qualimetrix\Infrastructure\Console\Terminal\Diagnostics\ErrorStream;
use Qualimetrix\Infrastructure\Console\Terminal\Glyphs\OutputEncoding;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Throwable;

/**
 * @qmx-threshold coupling.instability 0.818182 -- Early refusals must protect the same snapshot files and explicit inputs as command execution.
 */
final readonly class ConsoleDiagnostics
{
    public function __construct(
        public ErrorStream $errorStream,
        public RefusalPresenter $refusalPresenter,
        public OutOfMemoryHint $outOfMemoryHint,
    ) {}

    public static function protectBoundFiles(InputInterface $input, RefusalPresenter $presenter): void
    {
        RunTargetSession::protectBoundFiles($input, $presenter);
        $channels = $presenter->channels();
        try {
            if (str_starts_with($input->getFirstArgument() ?? '', 'snapshot:')) {
                foreach (ExplicitFiles::snapshotDirectories($input) as $directory) {
                    SnapshotLocation::open($directory, $channels->protectFile(...));
                }
            }
        } catch (Throwable) {
            $channels->protectAnswer();
            $channels->blockDiagnostics();
        }
    }

    public static function configureGlyphs(ErrorStream $stream): void
    {
        $stream->useGlyphMode(OutputEncoding::fromEnvironment(getenv('QMX_ASCII')));
    }

    public static function commandFormat(Command $command, InputInterface $input, ?string $requested): ?string
    {
        $definition = $command->getDefinition();
        if ($definition->hasOption('format')) {
            $option = $definition->getOption('format');
            $names = ['--format'];
            foreach (explode('|', $option->getShortcut() ?? '') as $shortcut) {
                if ($shortcut !== '') {
                    $names[] = '-' . $shortcut;
                }
            }
            $format = $input->getParameterOption($names, null);
            return \is_string($format) ? $format : null;
        }
        return $requested;
    }

    public static function fresh(): self
    {
        return self::around(OutOfMemoryHint::register());
    }

    public static function around(OutOfMemoryHint $hint): self
    {
        $stream = new ErrorStream();

        return new self($stream, new RefusalPresenter($stream), $hint);
    }
}
