<?php

declare(strict_types=1);

namespace QmxDirectiveAudit\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Subprocess\ChildProcess;

require_once \dirname(__DIR__, 2) . '/subprocess/ChildProcess.php';

final class DirectiveSweepAgreementTest extends TestCase
{
    #[Test]
    public function itProducesTheSameDirectiveVerdictsForNarrowAndFullSweeps(): void
    {
        $fixture = 'tests/Analysis/Policy/Inline/Fixtures/NarrowControl';
        $result = ChildProcess::run([
            \PHP_BINARY,
            'scripts/directive-narrow-control.php',
            '--target=' . $fixture,
            '--config=' . $fixture . '/qmx.yaml',
            '--require-heterogeneity',
            '--min-measured=4',
        ], \dirname(__DIR__, 3));

        self::assertSame(0, $result['exitCode'], $result['stdout'] . $result['stderr']);
    }
}
