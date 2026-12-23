<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Closure;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\PendingFileInterface;
use Qualimetrix\Core\FileTarget\Publication\StagedReplacement;
use Qualimetrix\Core\FileTarget\Resolution\TargetPath;

final readonly class PendingFile implements PendingFileInterface
{
    public function __construct(private ProjectDirectory $directory, private StagedReplacement $stage) {}

    public function append(iterable $chunks): void
    {
        $this->stage->append(self::batches($chunks));
    }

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

    public function publicationState(): string
    {
        return $this->stage->publicationState();
    }

    public function discard(): void
    {
        $this->stage->discard();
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
