<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Observation;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;

interface SpellingBindingInterface
{
    public function usesSpelling(ExternalClassSpellingInterface $source): bool;
}
