<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunTarget;

use Qualimetrix\Core\FileTarget\FileIdentity;
use Qualimetrix\Core\Path\AbsolutePath;

/** Descriptor identities are sampled at comparison time. */
final readonly class TargetIdentity
{
    public function __construct(
        public string $spelling,
        public ?AbsolutePath $path,
        public ?int $descriptor,
        public ?FileIdentity $identity,
    ) {}
}
