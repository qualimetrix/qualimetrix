<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Console\RunSetup;

use Qualimetrix\Analysis\Evidence\Measurement\Contract\ProjectNamespaceSourceControlInterface;
use Qualimetrix\Analysis\ProjectManifest\Contract\ComposerManifestReaderInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Composer\Contract\AnalysedInstallAnchorInterface;
use Qualimetrix\Infrastructure\Console\RunSetup\Observation\ObservedConfiguration;

/** Bind the analysed source to its two consumers before collection. */
final readonly class ProjectSourceConfigurator
{
    public function __construct(
        private ComposerManifestReaderInterface $manifestReader,
        private ProjectNamespaceSourceControlInterface $namespaceSource,
        private AnalysedInstallAnchorInterface $installAnchor,
    ) {}

    public function configure(RunConfiguration $run, ?ObservedConfiguration $observation): void
    {
        $facts = $this->manifestReader->read($run->projectRoot);
        $this->namespaceSource->bind($facts);
        if ($observation !== null && $run->projectScope->universe->manifestFacts !== $facts) {
            $observation->invalidate();
        }
        $this->installAnchor->pointAt($run->projectRoot->value(), array_map(static fn(AbsolutePath $path): string => $path->value(), $run->paths));
    }
}
