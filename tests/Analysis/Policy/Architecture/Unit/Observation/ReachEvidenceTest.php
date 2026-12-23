<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Observation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Reach\ReachOutput;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ReachEvidence;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;

#[CoversClass(ReachEvidence::class)]
final class ReachEvidenceTest extends TestCase
{
    #[Test]
    public function itEvaluatesEachQuestionAndChargesEachGapOncePerPreparedSet(): void
    {
        $routes = $complements = 0;
        foreach ([new ViewSet([], maxReachOutputBytes: 8192), new ViewSet([], maxReachOutputBytes: 8192)] as $views) {
            for ($i = 0; $i < 3; ++$i) {
                $evidence = ReachEvidence::forViews($views);
                $evidence->routes(static function (ReachOutput $output) use (&$routes): array {
                    ++$routes;

                    return ['routes' => [], 'gaps' => []];
                });
                $evidence->complement(static function (ReachOutput $output) use (&$complements): array {
                    ++$complements;

                    return ['roots' => [], 'possible' => [], 'uncertain' => [], 'unreached' => [], 'gap' => true];
                });
                $evidence->reserveGap('architecture.unreached-declaration');
            }
        }

        self::assertSame(2, $routes);
        self::assertSame(2, $complements);
    }
}
