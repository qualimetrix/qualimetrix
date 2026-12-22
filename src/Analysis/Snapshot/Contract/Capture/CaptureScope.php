<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use Qualimetrix\Analysis\Run\Contract\Configuration\ProjectScopeMeasurement;
use Qualimetrix\Analysis\Run\Contract\Observation\SourceRoster;

/** Project-local identity. Delivery options and diagnostic text do not participate. */
final readonly class CaptureScope
{
    /**
     * @param list<string> $exclusions
     * @param array{paths: list<string>, namespaces: list<string>} $suppressions
     */
    public function __construct(
        public ProjectScopeMeasurement $measurement,
        public string $configuration,
        public array $exclusions,
        public array $suppressions,
        public string $generated,
        public string $autoloadDev,
        public bool $literalNamespaceSuppression,
    ) {}

    public function covers(SourceRoster $roster): bool
    {
        return $this->measurement->judgement() === $roster->scope;
    }
}
