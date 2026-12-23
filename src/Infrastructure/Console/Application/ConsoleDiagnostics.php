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

final readonly class ConsoleDiagnostics
{
    public function __construct(
        public ErrorStream $errorStream,
        public RefusalPresenter $refusalPresenter,
        public OutOfMemoryHint $outOfMemoryHint,
    ) {}

    public static function beforeDispatch(InputInterface $input, RefusalPresenter $presenter): void
    {
        if ($input->hasParameterOption(['--working-dir', '-d'])) {
            $presenter->channels()->protectedFiles->markIncomplete();
        }
    }

    public static function protectBoundFiles(InputInterface $input, RefusalPresenter $presenter): void
    {
        RunTargetSession::protectBoundFiles($input, $presenter);
        // The command itself may have been misspelled.
        self::protectHistory($input, $presenter);
    }

    public static function protectHistory(InputInterface $input, RefusalPresenter|ErrorStream $presenter): void
    {
        $channels = $presenter->channels();
        $channels->protectedFiles->beginInspection();
        try {
            $clear = $input->hasParameterOption('--clear-cache', true)
                || ($input->hasOption('clear-cache') && $input->getOption('clear-cache') === true);
            foreach (ExplicitFiles::snapshotDirectories($input) as $directory) {
                if ($clear) {
                    SnapshotLocation::openForClear($directory, $channels->protectFile(...));
                } else {
                    SnapshotLocation::open($directory, $channels->protectFile(...));
                }
            }
            $channels->protectedFiles->finishInspection();
        } catch (Throwable) {
            $channels->protectedFiles->markIncomplete();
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
