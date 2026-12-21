<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Contract\Collection;

/** Evidence for the parser input only, independent of parsing success. */
final readonly class SourceProof
{
    public function __construct(
        public string $sha256,
        public int $length,
        public bool $generated,
        public SourceBinding $binding,
    ) {}
}
