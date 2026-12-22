<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Observation;

use Qualimetrix\Analysis\Run\Configuration\ProjectScopeCoverage;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Discovery\DiscoveredProjectFiles;
use Qualimetrix\Analysis\Run\Contract\Discovery\ProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedProjectFilesInterface;
use Qualimetrix\Analysis\Run\Discovery\Observation\ObservedSelection;

/** Verify the same captured universe on both sides of one discovery. */
final class SelectionScope
{
    private bool $initialAgreement = false;

    /** @param array{maxEntries:int, maxBytes:int}|null $limits */
    public function __construct(private readonly RunConfiguration $run, private readonly ?array $limits) {}

    public function discover(ProjectFilesInterface $files): ObservedSelection|DiscoveredProjectFiles
    {
        if (!$files instanceof ObservedProjectFilesInterface) {
            return $files->discover($this->run);
        }
        $this->initialAgreement = ProjectScopeCoverage::matches($this->run, $this->limits);
        if ($this->limits === null) {
            return $files->discoverObserved($this->run);
        }

        return $this->initialAgreement
            ? $files->discoverBounded($this->run, ...$this->limits)
            : $files->discover($this->run);
    }

    public function confirmed(): bool
    {
        return $this->initialAgreement && ProjectScopeCoverage::matches($this->run, $this->limits);
    }
}
