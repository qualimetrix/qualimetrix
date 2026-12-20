<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Terminal\ReportPublication;

use Qualimetrix\Infrastructure\Console\RunTarget\StandardOutput;
use Symfony\Component\Console\Output\OutputInterface;

final class OutputHelper
{
    public static function write(OutputInterface $output, string $content): void
    {
        StandardOutput::write($output, $content);
    }
}
