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
     * @param array{string, iterable<string>} $input
     * @param (Closure(Closure(): void): (Closure(): void))|null $registerExhaustion
     */
    public function __construct(
        private ?array $input,
        private readonly string $root,
        private readonly string $id,
        private readonly ?Closure $registerExhaustion,
    ) {}

    public function open(string $build): ImageSessionInterface
    {
        [$suffix, $chunks] = $this->input ?? throw new LogicException('Snapshot input already consumed.');
        $this->input = null;
        $workspace = ImageWorkspace::create($this->root, $this->registerExhaustion);
        try {
            $terminal = ImageEnvelope::extract($suffix, hash('sha256', $this->root), $this->id, $build, $chunks, $workspace->write(...));

            return new ImageSession($workspace, $terminal);
        } catch (Throwable $failure) {
            // Exception trace arguments can retain the copy callback and its lease.
            $workspace->release();
            throw $failure;
        }
    }

    /**
     * @param resource $handle
     *
     * @return iterable<string>
     */
    public static function chunks(mixed $handle): iterable
    {
        try {
            while (!feof($handle)) {
                [$bytes, $warning] = NativeCall::attempt(static fn() => fread($handle, 65_536));
                if ($warning !== null || $bytes === false || ($bytes === '' && !feof($handle))) {
                    throw new RuntimeException('Cannot read snapshot image.');
                }
                if ($bytes !== '') {
                    yield $bytes;
                }
            }
        } finally {
            fclose($handle);
        }
    }
}
