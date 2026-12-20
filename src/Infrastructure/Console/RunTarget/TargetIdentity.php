<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Console\Publication\ProcessStreams;

/** Descriptor identities are sampled at comparison time. */
final readonly class TargetIdentity
{
    public function __construct(
        public string $spelling,
        public ?AbsolutePath $path,
        public ?int $descriptor,
        private ?FileIdentity $pathIdentity,
    ) {}

    public function physical(): ?FileIdentity
    {
        return $this->descriptor === null ? $this->pathIdentity : ProcessStreams::identity($this->descriptor);
    }

    public function descriptorWritable(): ?bool
    {
        return $this->descriptor === null ? null : ProcessStreams::isWritable($this->descriptor);
    }
}
