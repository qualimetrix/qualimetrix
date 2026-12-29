<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Capture;

use Closure;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Contract\Observation\ExternalAnswerUnavailable;
use Qualimetrix\Analysis\Snapshot\Contract\Capture\InstallEvidence;

/** The graph checks its own ordered questions. Architecture consumes the reference tape. */
final class ClosedInstall implements ExternalSupertypeSourceInterface, ExternalClassSpellingInterface
{
    private int $position = 0;
    /** @var array<string, true> */
    private array $remaining;

    /** @param (Closure(int): void)|null $checkpoint */
    public function __construct(private readonly InstallEvidence $install, ?Closure $checkpoint = null)
    {
        // Spelling and ancestry share answers. Reserve the key list and set
        // once, before either caller can translate a lookup failure.
        $checkpoint?->__invoke(128 * \count($install->answers));
        $this->remaining = array_fill_keys(array_keys($install->answers), true);
    }

    public function declaredSpelling(string $className): ?string
    {
        return $this->answer($className)->declaredSpelling;
    }

    public function isConfigured(): bool
    {
        if (($this->install->demands[$this->position++] ?? null) !== $this->install->configured) {
            throw new ExternalAnswerUnavailable();
        }

        return $this->install->configured;
    }

    public function supertypesOf(string $fqcn): ExternalSupertypes
    {
        if (($this->install->demands[$this->position++] ?? null) !== $fqcn) {
            throw new ExternalAnswerUnavailable();
        }

        return $this->answer($fqcn);
    }

    public function exhausted(): bool
    {
        return $this->position === \count($this->install->demands)
            && $this->remaining === [];
    }

    private function answer(string $name): ExternalSupertypes
    {
        $answer = $this->install->answers[$name] ?? throw new ExternalAnswerUnavailable();
        unset($this->remaining[$name]);

        return $answer->answer;
    }

}
