<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot;

use Amp\CancelledException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachLimit;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\Recording;
use Qualimetrix\Analysis\Snapshot\Contract\Storage\SnapshotSelection;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Infrastructure\Console\Refusal\ReachFailure;
use RuntimeException;
use Throwable;

/** A nonzero code carries the guard's interruption status, including during cleanup. */
final class SnapshotFailure extends RuntimeException implements EnvironmentFailureInterface
{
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
        if ($signal === null && $primary instanceof ReachLimit) {
            throw new self($message, 4, $primary);
        }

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
            $message .= ' ' . ($primary instanceof ReachLimit ? ReachFailure::analysis($primary) : $primary->getMessage());
        }
        if ($cleanup !== null) {
            $message .= ' Snapshot cleanup failed: ' . $cleanup->getMessage();
        }

        return trim($message);
    }
}
