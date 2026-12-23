<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Cache\Snapshot\Root;

use Qualimetrix\Core\FileTarget\FileTargetFailure;
use Qualimetrix\Core\FileTarget\FileTargetFailureKind;
use RuntimeException;
use Throwable;

/**
 * @qmx-threshold coupling.cbo 24 -- Root, catalog, registration and publication admission share a closed refusal vocabulary and one translation of Core file failures.
 */
final class RootFailure extends RuntimeException
{
    public function __construct(public readonly RootRefusal $reason, ?Throwable $previous = null)
    {
        parent::__construct($reason->value, 0, $previous);
    }

    public static function isLockContention(Throwable $failure): bool
    {
        return $failure instanceof FileTargetFailure && $failure->kind === FileTargetFailureKind::LockBusy;
    }

    public static function translate(Throwable $failure): Throwable
    {
        if (!$failure instanceof FileTargetFailure) {
            return $failure;
        }

        return new self(match ($failure->kind) {
            FileTargetFailureKind::LockBusy => RootRefusal::Busy,
            FileTargetFailureKind::IdentityChanged, FileTargetFailureKind::Appeared => RootRefusal::Unsafe,
            default => RootRefusal::Unavailable,
        }, $failure);
    }
}
