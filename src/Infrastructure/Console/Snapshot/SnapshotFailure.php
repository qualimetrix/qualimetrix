<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Amp\CancelledException;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;

use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Infrastructure\Console\Refusal\ReachFailure;
use RuntimeException;
use Throwable;

/** Interruption takes precedence over an incomplete creation and any cleanup failure. */
final class SnapshotFailure extends RuntimeException implements EnvironmentFailureInterface
{
    public static function analysis(RuntimeException $error, ?string $refreshReason): never
    {
        $limit = ReachFailure::analysis($error);
        if ($limit !== null) {
            throw new self($limit, $refreshReason === null ? 4 : 0, $error);
        }
        // A bare pipeline exception is an internal failure, not a storage refusal.
        if ($error::class === RuntimeException::class) {
            throw new LogicException($error->getMessage(), previous: $error);
        }
        throw $error;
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
        $code = $primary instanceof self ? $primary->getCode() : 0;

        throw new self($message, $signal === null ? $code : 128 + $signal, $primary ?? $cleanup);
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
        if ($cleanup !== null) {
            $message .= ' Snapshot cleanup failed: ' . $cleanup->getMessage();
        }

        return trim($message);
    }
}
