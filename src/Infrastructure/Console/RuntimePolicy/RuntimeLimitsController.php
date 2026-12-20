<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RuntimePolicy;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\ConfigurationRefusal;
use Qualimetrix\Infrastructure\Console\Exhaustion\OutOfMemoryHint;
use RuntimeException;
use Throwable;

final readonly class RuntimeLimitsController
{
    private string $startupLimit;
    public function __construct(private OutOfMemoryHint $memoryHint)
    {
        $this->startupLimit = (string) \ini_get('memory_limit');
    }

    /**
     * Restores the process-start `memory_limit`. Failure here is not caused
     * by anything the run's configuration asked for — it is an environment
     * problem restoring a value nobody chose — so it stays a plain
     * `RuntimeException` rather than a {@see ConfigurationRefusal}.
     */
    public function reset(): void
    {
        $this->setMemoryLimit(
            $this->startupLimit,
            static fn(): Throwable => new RuntimeException('Cannot restore process-start memory_limit.'),
        );
        $this->memoryHint->limitSetBy(null);
    }

    /**
     * Applies a `memory_limit` the run's configuration requested. A value
     * that is syntactically valid but rejected by the runtime is the
     * configuration author's problem to fix, so failure here carries a
     * {@see ConfigurationRefusal}.
     */
    public function apply(RuntimeLimits $limits): void
    {
        if ($limits->memoryLimit !== null) {
            $this->setMemoryLimit(
                $limits->memoryLimit,
                static fn(): Throwable => $limits->refusal(\sprintf(
                    'Cannot set requested memory_limit "%s": the PHP runtime refused it. A limit below the memory this process already uses is refused.',
                    $limits->memoryLimit,
                )),
            );
            $this->memoryHint->limitSetBy($limits->authoredSource());
        }
    }

    /** @param callable(): Throwable $failure */
    private function setMemoryLimit(string $limit, callable $failure): void
    {
        set_error_handler(static fn(): bool => true);
        try {
            try {
                $previousLimit = ini_set('memory_limit', $limit);
            } catch (Throwable $exception) {
                $wrapped = $failure();
                throw $wrapped instanceof ConfigurationRefusal
                    ? ConfigurationRefusal::acrossLayers(
                        $wrapped->sources(),
                        $wrapped->position(),
                        $wrapped->summary(),
                        $exception,
                    )
                    : new RuntimeException($wrapped->getMessage(), 0, $exception);
            }
        } finally {
            restore_error_handler();
        }

        if ($previousLimit === false) {
            throw $failure();
        }
    }
}
