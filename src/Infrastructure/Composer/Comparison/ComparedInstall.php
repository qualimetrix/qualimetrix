<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Comparison;

use Closure;
use LogicException;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Run\Contract\Movement\ComparisonInstallInterface;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;

/** First placement and unmasked facts for each exact request in one comparison. */
final class ComparedInstall implements ComparisonInstallInterface
{
    public private(set) int $generation = 0;

    private bool $active = false;
    private ?SourceMask $mask = null;
    private ?ExternalSupertypeSourceInterface $previous = null;
    private bool $conflict = false;

    /** @var array<string, string|null> */
    private array $placements = [];

    /** @var array<string, ExternalSupertypes> */
    private array $answers = [];

    public function __construct(private readonly ComposerAutoloadMap $map) {}

    public function begin(): void
    {
        if ($this->active) {
            throw new LogicException('An install comparison is already active.');
        }
        ++$this->generation;
        $this->active = true;
    }

    public function active(): bool
    {
        return $this->active;
    }

    /** @param list<RelativePath> $paths */
    public function mask(AbsolutePath $projectRoot, array $paths): void
    {
        if (!$this->active || $this->mask !== null) {
            throw new LogicException('Source protection must be established once per comparison.');
        }
        $this->mask = new SourceMask($projectRoot, $paths);
        // Only head can have asked for a placement before discovery finished.
        foreach ($this->placements as $file) {
            if ($file !== null && $this->mask->protects($file)) {
                $this->conflict = true;
            }
        }
    }

    /** @param Closure(): ExternalSupertypeSourceInterface $factory */
    public function previousReader(Closure $factory): ExternalSupertypeSourceInterface
    {
        if ($this->mask === null) {
            throw new LogicException('Previous declarations require a masked comparison.');
        }

        return $this->previous ??= $factory();
    }

    /** @param Closure(string, string): ExternalSupertypes $read */
    public function lookup(ExternalSupertypeSourceInterface $reader, string $fqcn, Closure $read): ExternalSupertypes
    {
        if (!\array_key_exists($fqcn, $this->placements)) {
            $this->placements[$fqcn] = $this->map->fileFor($fqcn);
        }
        $file = $this->placements[$fqcn];
        if ($file === null) {
            return $this->answers[$fqcn] ??= ExternalSupertypes::notPlaced();
        }

        if ($this->mask?->protects($file) === true) {
            // A previous-side refusal must never become the shared head answer.
            if ($reader === $this->previous) {
                return ExternalSupertypes::notPlaced();
            }
            $this->conflict = true;
        }

        return $this->answers[$fqcn] ??= $read($file, $fqcn);
    }

    public function comparable(): bool
    {
        return !$this->conflict && $this->mask !== null && $this->mask->complete();
    }

    public function end(): void
    {
        $this->previous = null;
        $this->mask = null;
        $this->placements = [];
        $this->answers = [];
        $this->conflict = false;
        $this->active = false;
    }
}
