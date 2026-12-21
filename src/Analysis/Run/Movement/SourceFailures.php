<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Movement;

use Qualimetrix\Analysis\Policy\Architecture\Contract\Movement\MovementStatus;

/** Counts survive sample truncation and a later batch failure. */
final class SourceFailures
{
    /** @var array<string, int> */
    private array $counts = [];

    /** @var list<string> */
    private array $samples = [];

    public function record(string $reason, ?string $path = null): void
    {
        $this->counts[$reason] = ($this->counts[$reason] ?? 0) + 1;
        if ($path !== null && \count($this->samples) < 5 && !\in_array($path, $this->samples, true)) {
            $this->samples[] = $path;
        }
    }

    public function status(): ?MovementStatus
    {
        return $this->counts === [] ? null : new MovementStatus('unavailable', $this->counts, $this->samples);
    }
}
