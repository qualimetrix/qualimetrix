<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Terminal\ReportPublication;

use Qualimetrix\Infrastructure\Console\Publication\AnswerChannel;
use Qualimetrix\Infrastructure\Console\Publication\InvocationChannels;
use Qualimetrix\Infrastructure\Console\RunTarget\StandardOutput;
use Symfony\Component\Console\Output\OutputInterface;

final class OutputHelper
{
    public static function write(OutputInterface $output, string $content): void
    {
        StandardOutput::write($output, $content);
    }

    public static function writeJson(OutputInterface $output, string $content, InvocationChannels $invocation): void
    {
        StandardOutput::write($output, $content, static function ($borrowed) use ($output, $invocation): void {
            $invocation->commit(AnswerChannel::observe($output, $borrowed));
        });
    }
}
