<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Amp\CancelledException;
use Closure;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use RuntimeException;
use Throwable;

/** A nonzero code carries the guard's interruption status, including during cleanup. */
final class SnapshotFailure extends RuntimeException implements EnvironmentFailureInterface
{
    /**
     * Storage operations may refuse with a plain runtime exception. Once a
     * selection escapes, only typed deferred failures have that meaning.
     *
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     */
    public static function acquiring(Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (RuntimeException $failure) {
            if (self::isRefusal($failure)) {
                throw $failure;
            }
            throw new self($failure->getMessage(), previous: $failure);
        }
    }

    public static function isRefusal(Throwable $failure): bool
    {
        return $failure instanceof RefusalInterface || $failure instanceof EnvironmentFailureInterface;
    }

    public static function checkCancellation(?int $signal): void
    {
        if ($signal !== null) {
            throw new CancelledException();
        }
    }

    public static function finish(?Recording $recording, SnapshotSelection|Throwable $result, ?Throwable $cleanup, ?int $signal): SnapshotSelection
    {
        if ($signal === null && $cleanup === null) {
            if ($result instanceof SnapshotSelection) {
                return $result;
            }
            if (self::preserve($recording, $result)) {
                throw $result;
            }
        }
        $primary = $result instanceof Throwable ? $result : null;
        $message = self::diagnostic($recording, $primary, $cleanup);

        throw new self($message, $signal === null ? 0 : 128 + $signal, $primary ?? $cleanup);
    }

    private static function preserve(?Recording $recording, Throwable $failure): bool
    {
        if (!$failure instanceof RuntimeException || $failure instanceof RefusalInterface) {
            return true;
        }

        return $failure instanceof EnvironmentFailureInterface && ($recording?->publicationState() ?? 'pending') === 'pending';
    }

    private static function diagnostic(?Recording $recording, ?Throwable $primary, ?Throwable $cleanup): string
    {
        $message = match ($recording?->publicationState()) {
            'attempting' => 'Could not confirm snapshot ' . $recording->candidate . '.',
            'committed' => 'Snapshot ' . $recording->candidate . ' was published.',
            default => '',
        };
        if ($primary !== null && !$primary instanceof CancelledException) {
            $message .= ' ' . $primary->getMessage();
        }
        if ($cleanup !== null && !$cleanup instanceof CancelledException) {
            $message .= ' Snapshot cleanup failed: ' . $cleanup->getMessage();
        }

        return trim($message);
    }
}
