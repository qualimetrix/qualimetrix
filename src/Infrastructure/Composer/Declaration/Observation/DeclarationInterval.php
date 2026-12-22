<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use WeakReference;

/** Generation and placement state shared by all questions within one attempt. */
final class DeclarationInterval
{
    private readonly object $anchor;
    private readonly ?int $comparisonGeneration;
    public readonly bool $configured;
    private ?ComposerAutoloadMap $isolated = null;

    /**
     * @param WeakReference<ComposerAutoloadMap> $map
     * @param WeakReference<ComparedInstall>|null $comparison
     * @param WeakReference<ObservedDeclarationReaderInterface> $reader
     */
    public function __construct(
        private readonly WeakReference $map,
        private readonly ?WeakReference $comparison,
        private readonly WeakReference $reader,
        public readonly ?InstallInputs $inputs,
    ) {
        $install = $map->get() ?? throw new DeclarationObservationUnavailable();
        $this->anchor = $install->anchor;
        $this->configured = $install->isConfigured();
        $this->comparisonGeneration = $comparison?->get()?->generation;
    }

    public function current(): bool
    {
        $map = $this->map->get();

        return $map?->anchor === $this->anchor && $map->isConfigured() === $this->configured
            && $this->outsideComparison()
            && $this->reader->get() !== null && $this->bound($map);
    }

    private function outsideComparison(): bool
    {
        $window = $this->comparison?->get();

        return $window?->generation === $this->comparisonGeneration && $window?->active() !== true;
    }

    private function bound(ComposerAutoloadMap $map): bool
    {
        return $this->inputs === null || ($map->inputs() === $this->inputs
            && $this->inputs->proof->anchor === $this->anchor && $this->inputs->proof->budget->valid);
    }

    public function additional(string $request): DeclarationRead
    {
        $reader = $this->owner();
        if ($this->inputs === null || !InstallInputs::canObservePaths()) {
            throw new DeclarationObservationUnavailable();
        }
        $map = $this->map->get() ?? throw new DeclarationObservationUnavailable();
        $this->isolated ??= $map->isolated(new InstallInputs($this->inputs->proof, true));

        $path = $this->isolated->fileFor($request);
        if ($path === null) {
            return new DeclarationRead($request, ExternalSupertypes::notPlaced());
        }
        $bytes = $this->isolated->inputs()?->read($path);
        if (!\is_string($bytes)) {
            throw new DeclarationObservationUnavailable();
        }

        return $reader->additional($request, $path, $bytes, $this->inputs->proof->budget);
    }

    public function owner(): ObservedDeclarationReaderInterface
    {
        return $this->reader->get() ?? throw new DeclarationObservationUnavailable();
    }

    public function release(): void
    {
        $this->isolated = null;
    }
}
