<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageEnvelope;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\ImageSessionInterface;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Cache\Snapshot\SQLite\ImageWorkspace;
use RuntimeException;
use Throwable;

final class HeldImage
{
    /**
     * @param array{string, resource} $input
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
        [$suffix, $handle] = $this->input ?? throw new LogicException('Snapshot input already consumed.');
        $this->input = null;
        $workspace = null;
        try {
            $workspace = ImageWorkspace::create($this->root, $this->registerExhaustion, $this->ceiling);
            $terminal = ImageEnvelope::extract(
                $suffix,
                hash('sha256', $this->root),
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
