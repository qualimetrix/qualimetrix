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

    public static function protectBoundFiles(InputInterface $input, RefusalPresenter $presenter, bool $directoryReady): void
    {
        RunTargetSession::protectBoundFiles($input, $presenter);
        try {
            $command = $input->getFirstArgument() ?? '';
            if ($command === 'check' || str_starts_with($command, 'snapshot:')) {
                if (!$directoryReady && $input->hasParameterOption(['--working-dir', '-d'], true)) {
                    $presenter->channels()->protectedFiles->markIncomplete();

                    return;
                }
                self::protectHistory($input, $presenter);
            }
        } catch (Throwable) {
            $presenter->channels()->protectedFiles->markIncomplete();
        }
    }

    public static function protectHistory(InputInterface $input, RefusalPresenter|ErrorStream $presenter): void
    {
        $channels = $presenter->channels();
        $channels->protectedFiles->beginInspection();
        try {
            foreach (ExplicitFiles::snapshotDirectories($input) as $directory) {
                SnapshotLocation::open($directory, $channels->protectFile(...), $input->hasParameterOption('--clear-cache', true));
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
