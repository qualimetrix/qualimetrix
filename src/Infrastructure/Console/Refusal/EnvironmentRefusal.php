<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Refusal;

use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusalInterface;
use Qualimetrix\Analysis\Configuration\Contract\Refusal\RefusedPosition;
use Qualimetrix\Core\Environment\EnvironmentFailureInterface;
use Qualimetrix\Infrastructure\Console\Exhaustion\ReachFailure;
use RuntimeException;
use Throwable;

final class EnvironmentRefusal extends RuntimeException implements RefusalInterface
{
    private function __construct(
        private readonly string $summary,
        ?Throwable $previous = null,
        private readonly bool $aboutStandardOutput = false,
    ) {
        parent::__construct($summary, 0, $previous);
    }

    public static function aboutFile(string $path, string $operation, string $reason): self
    {
        return new self(\sprintf('Cannot %s file "%s": %s', $operation, $path, $reason));
    }

    /** Refuses standard output itself, so the refusal must not be written there. */
    public static function aboutStandardOutput(string $reason): self
    {
        return new self(\sprintf('Cannot write the report to standard output: %s', $reason), null, true);
    }

    public function isAboutStandardOutput(): bool
    {
        return $this->aboutStandardOutput;
    }

    public static function aboutDirectory(string $path, string $operation, string $detail): self
    {
        return new self(\sprintf('Cannot %s directory "%s": %s', $operation, $path, $detail));
    }

    public static function aboutContention(string $path, string $detail): self
    {
        return new self(\sprintf('File target "%s" changed during use: %s', $path, $detail));
    }

    public static function aboutCapability(string $function, string $feature, string $advice): self
    {
        return new self(\sprintf('%s requires %s. %s', $feature, $function, $advice));
    }

    public static function fromFailure(EnvironmentFailureInterface $failure): self
    {
        $message = ReachFailure::analysis($failure, $failure->getPrevious()) ?? $failure->getMessage();

        return new self($message, $failure);
    }

    public function summary(): string
    {
        return $this->summary;
    }

    public function position(): ?RefusedPosition
    {
        return null;
    }

    public function sources(): ?array
    {
        return null;
    }

    public function further(): array
    {
        return [];
    }
}
