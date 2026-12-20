<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Base;

use Closure;
use Qualimetrix\Analysis\Run\Contract\Movement\BaseSourceInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\GitProcessAvailability;
use RuntimeException;
use Symfony\Component\Process\Process;

final readonly class GitBaseSource implements BaseSourceInterface
{
    public function __construct(private AbsolutePath $root) {}

    public function read(array $versions, Closure $accept): void
    {
        if ($versions === []) {
            return;
        }
        if (!GitProcessAvailability::isAvailable()) {
            throw new RuntimeException('Git batch process unavailable.');
        }

        $batch = new BlobBatch($versions);
        $process = new Process(['git', '--no-replace-objects', 'cat-file', '--batch'], $this->root->value());
        $this->run($process, $batch, $accept, 120.0);
    }

    /** @param Closure(string, string): void $accept */
    private function run(Process $process, BlobBatch $batch, Closure $accept, float $seconds): void
    {
        $process->setInput($batch->input());
        $process->disableOutput();
        $process->setTimeout($seconds);
        $deadline = hrtime(true) + $seconds * 1e9;
        $deliver = static function (string $path, string $bytes) use ($accept, $deadline): void {
            self::checkDeadline($deadline);
            $accept($path, $bytes);
            self::checkDeadline($deadline);
        };

        $reading = $batch;
        try {
            $exit = $process->run(self::receiver($reading, $deliver));
        } finally {
            // stop() can drain more stdout after a decoder or consumer exception.
            $reading = null;
            $process->stop(0);
        }

        self::checkDeadline($deadline);
        if ($exit !== 0) {
            throw new RuntimeException('Git batch process failed.');
        }
        $batch->finish();
    }

    /** @param Closure(string, string): void $deliver */
    private static function receiver(?BlobBatch &$reading, Closure $deliver): Closure
    {
        return static function (string $type, string $chunk) use (&$reading, $deliver): void {
            if ($type === Process::OUT) {
                $reading?->push($chunk, $deliver);
            }
        };
    }

    private static function checkDeadline(float $deadline): void
    {
        if (hrtime(true) >= $deadline) {
            throw new RuntimeException('Git batch deadline exceeded.');
        }
    }
}
