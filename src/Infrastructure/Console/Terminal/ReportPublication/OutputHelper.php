<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Terminal\ReportPublication;

use Closure;
use Qualimetrix\Infrastructure\Console\Publication\AnswerChannel;
use Qualimetrix\Infrastructure\Console\Publication\InvocationChannels;
use Qualimetrix\Infrastructure\Console\RunTarget\ExplicitFiles;
use Qualimetrix\Infrastructure\Console\RunTarget\RunInputs;
use Qualimetrix\Infrastructure\Console\RunTarget\StandardOutput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class OutputHelper
{
    /** @return Closure(Closure): void */
    public static function inputProtection(OutputInterface $output, InvocationChannels $invocation, string $format = 'json'): Closure
    {
        return RunInputs::standardAnswer($invocation, $output, $format)->protectStandardAnswer(...);
    }

    public static function observeInputs(InputInterface $input, InvocationChannels $invocation): void
    {
        ExplicitFiles::bound($input, $invocation->protectFile(...));
    }

    /** @param resource|null $borrowed */
    public static function requireAnswer(OutputInterface $output, InvocationChannels $invocation, mixed $borrowed = null): AnswerChannel
    {
        $channels = AnswerChannel::observe($output, $borrowed);
        RunInputs::requireStandardAnswer($invocation, $channels);

        return $channels;
    }

    public static function write(OutputInterface $output, string $content): void
    {
        StandardOutput::write($output, $content);
    }

    public static function writeJson(OutputInterface $output, string $content, InvocationChannels $invocation): void
    {
        StandardOutput::write($output, $content, static function ($borrowed) use ($output, $invocation): void {
            $invocation->commit(self::requireAnswer($output, $invocation, $borrowed));
        });
    }
}
