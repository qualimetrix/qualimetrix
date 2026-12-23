<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\Snapshot\Export;

use Closure;
use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Infrastructure\Console\RunTarget\RunTargets;
use Qualimetrix\Infrastructure\Console\Snapshot\Automatic\SnapshotInputs;
use Qualimetrix\Infrastructure\Console\Snapshot\Export\Document\ExportInput;
use Symfony\Component\Console\Output\OutputInterface;

/** Retain both preflight lookups through claim and every borrowed stream write. */
final class ExportTarget
{
    /** @var Closure(?FileIdentity): ?string */
    private Closure $lookup;
    private readonly ?string $destination;

    public function __construct(private readonly RunTargets $targets, ExportInput $request, SnapshotInputs $history)
    {
        $this->destination = $request->destination;
        if ($this->destination === null) {
            $targets->reportOnStandardOutput();
        } else {
            $targets->judge('--output', $this->destination);
            $targets->assertOutsideSnapshotStorage($history->storageDirectory);
        }
        $this->lookup = $history->including(static fn(): null => null);
        $targets->protectInputs($this->lookup);
    }

    /** @param Closure(?FileIdentity): ?string $lookup */
    public function protect(Closure $lookup): void
    {
        $previous = $this->lookup;
        $this->lookup = static fn(?FileIdentity $identity): ?string => $previous($identity) ?? $lookup($identity);
        $this->targets->protectInputs($this->lookup);
    }

    public function claim(): void
    {
        $this->targets->claim($this->lookup);
    }

    /** @param iterable<string> $chunks */
    public function publish(OutputInterface $output, iterable $chunks): void
    {
        if ($this->destination === null) {
            $this->targets->writeStandardOutput($output, $chunks);
        } else {
            $this->targets->writeChunks('--output', $chunks);
        }
    }
}
