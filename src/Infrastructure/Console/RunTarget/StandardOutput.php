<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Closure;
use Qualimetrix\Core\FileTarget\Publication\HeldTarget;
use Qualimetrix\Infrastructure\Console\Refusal\EnvironmentRefusal;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * Writes serialized console output without parsing literal markup.
 */
final class StandardOutput
{
    /**
     * Publishes a command answer at QUIET verbosity, preserving raw bytes and checked stream writes.
     * Application normalizes --silent to QUIET, so its answers survive too.
     *
     * @param (Closure(resource|null): void)|null $beforeWrite Checks the borrowed handle, or null for an opaque output.
     */
    public static function write(OutputInterface $output, string $content, ?Closure $beforeWrite = null): void
    {
        if ($output->getVerbosity() < OutputInterface::VERBOSITY_QUIET) {
            return;
        }
        if ($output instanceof StreamOutput) {
            $stream = $output->getStream();
            if (!\is_resource($stream)) {
                throw EnvironmentRefusal::aboutStandardOutput('cannot inspect the report stream');
            }
            $beforeWrite?->__invoke($stream);
            $spelling = stream_get_meta_data($stream)['uri'] ?? 'console output stream';
            HeldTarget::writeToStream($stream, $content, $spelling);

            return;
        }

        $beforeWrite?->__invoke(null);
        $output->write($content, false, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
    }
}
