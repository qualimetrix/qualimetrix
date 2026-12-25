<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;

/** Prepares the configured policy for a project whose classes exist by name. */
interface HypotheticalPolicyInterface
{
    /**
     * What the project does not state about its classes stays unknown, all along
     * the ancestry, and leaves the answers that depend on it open.
     *
     * @return array<string, array<string, LayerAnswer>> view => asked class => answer
     */
    public function prepare(HypotheticalProject $project, DependencyGraphInterface $graph): array;

    public function reset(): void;
}
