<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Closure;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\WorkspaceCleanup;

final readonly class PendingFile
{
    public function __construct(private ProjectDirectory $directory, private StagedReplacement $stage) {}

    /**
     * @param iterable<string> $chunks
     * @param Closure(): void $checkCancellation
     */
    public function publish(iterable $chunks, string $suffix, Closure $checkCancellation): void
    {
        $this->stage->seal(self::batches($chunks));
        $id = Catalog::publicationId($suffix);
        $this->directory->locked(true, function () use ($id, $suffix, $checkCancellation): void {
            $order = Catalog::scan($this->directory->path, $id)->nextOrder();
            $path = $this->directory->path->value() . '/' . $order . '-' . $suffix;
            $this->stage->publishNew(TargetPath::resolve($path), $checkCancellation);
        });
    }

    /** @return 'pending'|'attempting'|'committed' */
    public function publicationState(): string
    {
        return $this->stage->publicationState();
    }

    public function discard(): void
    {
        WorkspaceCleanup::protect($this->stage->discard(...));
    }

    /**
     * @param iterable<string> $chunks
     *
     * @return iterable<string>
     */
    private static function batches(iterable $chunks): iterable
    {
        $buffer = '';
        foreach ($chunks as $chunk) {
            if ($buffer !== '' && \strlen($buffer) + \strlen($chunk) > 65_536) {
                yield $buffer;
                $buffer = '';
            }
            if (\strlen($chunk) >= 65_536) {
                yield $chunk;
                continue;
            }
            $buffer .= $chunk;
        }
        if ($buffer !== '') {
            yield $buffer;
        }
    }
}
