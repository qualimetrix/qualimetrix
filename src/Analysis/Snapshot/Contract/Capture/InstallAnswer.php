<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Snapshot\Contract\Capture;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;

/** Private placement and source evidence for one exact spelling. */
final readonly class InstallAnswer
{
    public function __construct(
        public ExternalSupertypes $answer,
        public ?string $path,
        public ?int $length,
        public ?string $digest,
    ) {}
}
