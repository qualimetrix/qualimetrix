<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Integration;

use DOMDocument;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterRegistryInterface;
use Qualimetrix\Reporting\Coverage\ReportCoverage;
use Qualimetrix\Reporting\ReportBuilder;

#[CoversClass(ReportCoverage::class)]
final class MovementComparisonFormatterTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, int>}> */
    public static function comparisons(): iterable
    {
        yield 'empty delta' => ['complete', []];
        yield 'partial' => ['partial', ['unknown-move-assignment' => 7, 'unknown-new-assignment' => 2]];
        yield 'unavailable' => ['unavailable', ['duplicate-head-declaration' => 9]];
    }

    /** @param array<string, int> $reasons */
    #[Test]
    #[DataProvider('comparisons')]
    public function itSeparatesExecutionFromFileCoverage(string $status, array $reasons): void
    {
        $complete = $status === 'complete';
        $coverage = new ReportCoverage(1, 1, 0, 0, movement: [
            'executionComplete' => $complete,
            'status' => $status,
            'reasons' => $reasons,
            'samples' => $complete ? [] : ["src/<x>&\n\x1b\xFF%FF\u{202E}.php"],
        ]);
        self::assertTrue($coverage->isComplete());
        self::assertSame((new ReportCoverage(1, 1, 0, 0))->toArray(), $coverage->toArray());
        self::assertStringContainsString('analysed working context', (string) $coverage->movementNote());

        /** @var FormatterRegistryInterface $registry */
        $registry = (new ContainerFactory())->create()->get(FormatterRegistryInterface::class);
        $report = ReportBuilder::create()->filesAnalyzed(1)->coverage($coverage)->build();
        $context = new FormatterContext(useColor: false);
        $render = static fn(string $format): string => $registry->get($format)->format($report, $context)->body;

        $json = json_decode($render('json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($coverage->toArray(), $json['coverage']);
        self::assertSame([
            'status' => $status,
            'reasons' => $reasons,
            'samples' => $complete ? [] : ['src/<x>&%0A%1B%FF%25FF%E2%80%AE.php'],
            'context' => 'selected PHP delta in the analysed working context',
        ], $json['movementComparison']);

        $run = json_decode($render('sarif'), true, 512, \JSON_THROW_ON_ERROR)['runs'][0];
        self::assertSame([], $run['results']);
        $invocation = $run['invocations'][0];
        self::assertSame($complete, $invocation['executionSuccessful']);
        self::assertCount($complete ? 0 : 1, $invocation['toolExecutionNotifications']);

        $checkstyle = $render('checkstyle');
        $xml = new DOMDocument();
        self::assertTrue($xml->loadXML($checkstyle));
        self::assertCount($complete ? 0 : 1, $xml->getElementsByTagName('error'));
        $github = $render('github');
        $html = $render('html');
        self::assertStringNotContainsString('data-qmx-coverage="incomplete"', $html);
        if ($complete) {
            self::assertSame('', $github);
            self::assertStringNotContainsString('data-qmx-movement="incomplete"', $html);
            return;
        }

        self::assertSame($json['movementComparison'], $invocation['toolExecutionNotifications'][0]['properties']['movementComparison']);
        self::assertStringContainsString('name="[analysis]"', $checkstyle);
        self::assertStringContainsString('source="qmx.movement.incomplete"', $checkstyle);
        self::assertStringStartsWith('::error title=movement.incomplete::', $github);
        self::assertSame(1, substr_count($github, "\n"));
        self::assertStringContainsString('%250A%251B%25FF', $github);
        self::assertStringContainsString('data-qmx-movement="incomplete"', $html);
        self::assertStringContainsString('src/&lt;x&gt;&amp;%0A%1B%FF', $html);
        foreach (['text', 'summary', 'health'] as $format) {
            $text = $render($format);
            self::assertStringNotContainsString('Analysis complete:', $text);
            self::assertStringContainsString('Git movement comparison ' . $status, $text);
            foreach ($reasons as $reason => $count) {
                self::assertStringContainsString($reason . ': ' . $count, $text);
            }
        }
    }

    #[Test]
    public function itKeepsInactiveAndProcessWideFailuresDistinct(): void
    {
        self::assertNull((new ReportCoverage(0, 0, 0, 0))->movementNote());
        $coverage = new ReportCoverage(0, 0, 0, 0, movement: [
            'executionComplete' => false,
            'status' => 'unavailable',
            'reasons' => ['install-conflict' => 1],
            'samples' => [],
        ]);
        self::assertStringContainsString('install-conflict: 1', (string) $coverage->movementNote());
        self::assertStringNotContainsString('Examples:', (string) $coverage->movementNote());
    }
}
