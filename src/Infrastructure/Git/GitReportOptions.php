<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git;

/** Evidence and namespace widening requested by one report. */
final readonly class GitReportOptions
{
    public function __construct(
        public bool $includeParentNamespaces = true,
        public bool $movement = false,
        public bool $lines = false,
    ) {}
}
