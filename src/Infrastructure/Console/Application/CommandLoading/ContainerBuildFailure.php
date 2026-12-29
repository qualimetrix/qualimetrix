<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Application\CommandLoading;

use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Throwable;

final class ContainerBuildFailure extends LogicException
{
    public static function resolving(Throwable $failure): self
    {
        if ($failure instanceof RefusalInterface || $failure instanceof EnvironmentFailureInterface) {
            throw $failure;
        }

        return new self($failure->getMessage(), 0, $failure);
    }
}
