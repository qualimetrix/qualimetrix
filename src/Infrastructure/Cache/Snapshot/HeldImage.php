<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageEnvelope;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageBudget;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\LinkedWorkspace;
use RuntimeException;
use Throwable;

final class HeldImage
{
    /**
     * @param array{string, resource, ?string} $input
     * @param (Closure(Closure(): void): (Closure(): void))|null $registerExhaustion
     * @param 'strict'|'query' $mode
     */
    public function __construct(
        private ?array $input,
        private readonly string $root,
        private readonly string $id,
        private readonly ?Closure $registerExhaustion,
        private readonly ?int $ceiling = null,
        private readonly string $mode = 'strict',
    ) {}

    public function __destruct()
    {
        if ($this->input !== null) {
            fclose($this->input[1]);
        }
    }

    public function open(string $build): ImageSessionInterface
    {
        [$suffix, $handle, $path] = $this->input ?? throw new LogicException('Snapshot input already consumed.');
        $this->input = null;
        $workspace = null;
        try {
            $project = hash('sha256', $this->root);
            $ceiling = $this->ceiling ?? ImageBudget::ceiling();
            // QMX never edits a publication in place. A private link survives history removal.
            if ($this->mode === 'query' && $path !== null && \function_exists('link')) {
                ImageBudget::check($ceiling);
                [$size, $tail] = self::tail($handle);
                [$terminal, $length] = ImageEnvelope::inspect($suffix, $project, $this->id, $build, $size, $tail);
                $workspace = LinkedWorkspace::acquire($this->root, $path, $handle, $size, $length, $ceiling, $this->registerExhaustion);
                if ($workspace !== null) {
                    return ImageSession::extracted($workspace, $terminal);
                }
                if (!rewind($handle)) {
                    throw new RuntimeException('Cannot rewind snapshot image.');
                }
            }
            $workspace = ImageWorkspace::create($this->root, $this->registerExhaustion, $ceiling);
            $terminal = ImageEnvelope::extract(
                $suffix,
                $project,
                $this->id,
                $build,
                self::chunks($handle),
                $workspace->write(...),
                $this->mode,
            );

            return ImageSession::extracted($workspace, $terminal);
        } catch (Throwable $failure) {
            // Exception trace arguments can retain the copy callback and its lease.
            $workspace?->release();
            throw $failure;
        } finally {
            // A build refusal can precede the generator's first instruction.
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     *
     * @return array{int, string}
     */
    private static function tail(mixed $handle): array
    {
        [$stat, $warning] = NativeCall::attempt(static fn() => fstat($handle));
        if ($stat === false || $warning !== null) {
            throw new RuntimeException('Cannot inspect snapshot image.');
        }
        $size = $stat['size'];
        $offset = max(0, $size - ImageEnvelope::TAIL_BYTES);
        [$tail, $warning] = NativeCall::attempt(static fn() => stream_get_contents($handle, ImageEnvelope::TAIL_BYTES, $offset));
        if ($tail === false || $warning !== null || \strlen($tail) !== $size - $offset) {
            throw new RuntimeException('Cannot read snapshot image footer.');
        }

        return [$size, $tail];
    }

    /**
     * @param resource $handle
     *
     * @return iterable<string>
     */
    private static function chunks(mixed $handle): iterable
    {
        while (!feof($handle)) {
            [$bytes, $warning] = NativeCall::attempt(static fn() => fread($handle, 65_536));
            if ($warning !== null || $bytes === false || ($bytes === '' && !feof($handle))) {
                throw new RuntimeException('Cannot read snapshot image.');
            }
            if ($bytes !== '') {
                yield $bytes;
            }
        }
    }
}
