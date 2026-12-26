<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\HealthVocabulary;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\ComputedMetrics\ComputedMetricDefaults;
use Qualimetrix\Core\Symbol\SymbolLevel;

/** A reader recalculates a score from the published formula, so it is the one the product evaluates. The level written above a formula is not read. */
final class PublishedFormulasTest extends TestCase
{
    #[Test]
    #[TestWith(['health-scores.md'])]
    #[TestWith(['health-scores.ru.md'])]
    public function itPublishesTheFormulasOfEveryHealthScore(string $page): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/manual/reference/' . $page);
        $definitions = ComputedMetricDefaults::getDefaults();
        self::assertCount(6, $definitions);

        foreach ($definitions as $name => $definition) {
            $section = explode('**Rule ID:** `', explode('**Rule ID:** `' . $name . "`\n", $source, 2)[1] ?? '', 2)[0];
            preg_match_all('/^```text\n(clamp\(.*)\n```$/m', $section, $published);
            $formulas = array_map($definition->getFormulaForLevel(...), [SymbolLevel::Class_, SymbolLevel::Namespace_, SymbolLevel::Project]);

            self::assertSame(array_values(array_unique($formulas)), $published[1], $name);
        }
    }
}
