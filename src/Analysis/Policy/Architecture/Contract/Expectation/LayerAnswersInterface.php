<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\Contract\Expectation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;

/** Says which layers the prepared policy gives the classes of a hypothetical project. */
interface LayerAnswersInterface
{
    /**
     * A class whose facts nobody stated gets a closed answer only when no
     * possible fact could change it.
     *
     * @param DependencyGraphInterface $graph the graph the policy was prepared with
     *
     * @return array<string, array<string, LayerAnswer>> view => class => answer
     */
    public function answers(HypotheticalProject $project, DependencyGraphInterface $graph): array;
}
