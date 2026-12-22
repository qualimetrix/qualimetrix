<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Composer\Declaration\Observation;

use Qualimetrix\Infrastructure\Composer\Comparison\ComparedInstall;
use Qualimetrix\Infrastructure\Composer\ComposerAutoloadMap;
use Qualimetrix\Infrastructure\Composer\Observation\InstallInputs;
use WeakReference;

/** Controller traces may outlive all three services, including between retries. */
final readonly class DeclarationOrigin
{
    /** @var WeakReference<ObservedDeclarationReaderInterface> */
    private WeakReference $reader;

    /** @var WeakReference<ComposerAutoloadMap> */
    private WeakReference $map;

    /** @var WeakReference<ComparedInstall>|null */
    private ?WeakReference $comparison;

    public function __construct(ObservedDeclarationReaderInterface $reader, ComposerAutoloadMap $map, ?ComparedInstall $comparison)
    {
        $this->reader = WeakReference::create($reader);
        $this->map = WeakReference::create($map);
        $this->comparison = $comparison === null ? null : WeakReference::create($comparison);
    }

    public function interval(?InstallInputs $inputs): DeclarationInterval
    {
        if ($this->reader->get() === null || ($this->comparison !== null && $this->comparison->get() === null)) {
            throw new DeclarationObservationUnavailable();
        }

        return new DeclarationInterval($this->map, $this->comparison, $this->reader, $inputs);
    }
}
