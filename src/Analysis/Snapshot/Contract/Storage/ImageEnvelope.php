<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Storage;

use Closure;
use Qualimetrix\Analysis\Snapshot\Format\ImageFrame;
use Qualimetrix\Analysis\Snapshot\Format\Publication;
use UnexpectedValueException;

final readonly class ImageEnvelope
{
    public const int TAIL_BYTES = ImageFrame::TAIL_BYTES;

    private function __construct(
        public string $suffix,
        public string $terminal,
        private int $length,
        private string $digest,
    ) {}

    /**
     * @param iterable<string> $image
     * @param Closure(string): string $terminal
     */
    public static function seal(string $suffix, int $length, iterable $image, Closure $terminal): self
    {
        $footer = ImageFrame::footer($length);
        $hash = hash_init('sha256');
        $bytes = 0;
        foreach ($image as $piece) {
            $bytes += \strlen($piece);
            hash_update($hash, $piece);
        }
        hash_update($hash, $footer);
        $digest = hash_final($hash);
        $line = $terminal($digest);
        ImageFrame::checkSize($length, $line);
        if ($bytes !== $length || Publication::read($line, $digest)->suffix() !== $suffix) {
            throw new UnexpectedValueException('Invalid sealed snapshot image.');
        }

        return new self($suffix, $line, $length, $digest);
    }

    /**
     * @param iterable<string> $chunks
     * @param Closure(iterable<string>): void $copy
     * @param 'strict'|'query' $mode
     */
    public static function extract(
        string $suffix,
        string $project,
        string $id,
        string $build,
        iterable $chunks,
        Closure $copy,
        string $mode = 'strict',
    ): string {
        self::checkBuild($suffix, $build);
        $image = ImageFrame::extract($chunks, $mode);
        $copy($image);
        if ($image->valid()) {
            throw new UnexpectedValueException('Incomplete snapshot image transfer.');
        }
        $terminal = $image->getReturn();
        self::checkIdentity($terminal, $project, $id, $suffix);

        return $terminal;
    }

    /** @return array{string, int} */
    public static function inspect(string $suffix, string $project, string $id, string $build, int $size, string $tail): array
    {
        self::checkBuild($suffix, $build);
        [$terminal, $length] = ImageFrame::inspect($size, $tail);
        self::checkIdentity($terminal, $project, $id, $suffix);

        return [$terminal, $length];
    }

    private static function checkBuild(string $suffix, string $build): void
    {
        if (Publication::buildOf($suffix) !== $build) {
            throw new UnexpectedValueException('Incompatible snapshot: another QMX build or PHP runtime created it. Create a new snapshot, or read this one with that build.');
        }
    }

    private static function checkIdentity(string $terminal, string $project, string $id, string $suffix): void
    {
        $publication = Publication::read($terminal, null);
        if ([$publication->project, $publication->id, $publication->suffix()] !== [$project, $id, $suffix]) {
            throw new UnexpectedValueException('Misplaced snapshot image.');
        }
    }

    /**
     * @param iterable<string> $image
     *
     * @return iterable<string>
     */
    public function publish(iterable $image): iterable
    {
        $footer = ImageFrame::footer($this->length);
        $hash = hash_init('sha256');
        $remaining = $this->length;
        foreach ($image as $piece) {
            $remaining -= \strlen($piece);
            if ($remaining < 0) {
                throw new UnexpectedValueException('Snapshot image grew after validation.');
            }
            hash_update($hash, $piece);
            yield $piece;
        }
        hash_update($hash, $footer);
        if ($remaining !== 0 || hash_final($hash) !== $this->digest) {
            throw new UnexpectedValueException('Snapshot image changed after validation.');
        }
        yield $footer . $this->terminal;
    }
}
