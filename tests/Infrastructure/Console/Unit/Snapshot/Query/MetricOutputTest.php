<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit\Snapshot\Query;

use JsonException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\MetricOutput;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer;

#[CoversClass(MetricOutput::class)]
#[CoversClass(QueryAnswer::class)]
final class MetricOutputTest extends TestCase
{
    private const array HEADER = [
        'id' => 'fixed-id', 'created' => 1, 'status' => 'fixed snapshot', 'complete' => false,
        'measurement' => ['status' => 'available', 'mode' => 'full', 'scope' => 'narrowed'],
    ];

    #[Test]
    #[TestWith(['4'])]
    #[TestWith(['-1'])]
    public function itPreservesRecordedNumbersAndRestoresCallerPrecision(string $precision): void
    {
        $original = ini_set('serialize_precision', $precision);
        self::assertNotFalse($original);
        try {
            $numbers = [1.0000000000000002, -0.0, 1.0, 1, \PHP_INT_MIN, \PHP_INT_MAX, 9007199254740993];
            $answer = QueryAnswer::metrics(self::HEADER + ['values' => $numbers]);
            $json = $answer->render('json');
            self::assertSame($precision, \ini_get('serialize_precision'));
            self::assertSame($numbers, json_decode($json, true, flags: \JSON_THROW_ON_ERROR)['values']);
            self::assertStringContainsString('[1.0000000000000002,-0.0,1.0,1,', $json);
            $text = $answer->render('text');
            self::assertSame($precision, \ini_get('serialize_precision'));
            foreach (['1.0000000000000002', '-0.0', '1.0', '1', (string) \PHP_INT_MIN, (string) \PHP_INT_MAX, '9007199254740993'] as $token) {
                self::assertStringContainsString('  ' . $token . "\n", $text);
            }
            try {
                QueryAnswer::metrics(self::HEADER + ['value' => \NAN])->render('json');
                self::fail('An unclassified nonfinite value must fail encoding.');
            } catch (JsonException) {
                self::assertSame($precision, \ini_get('serialize_precision'));
            }
        } finally {
            ini_set('serialize_precision', $original);
        }
    }

    #[Test]
    public function itKeepsByteFramesRepeatsQualityAndIndependentOmissions(): void
    {
        $site = ['target' => "%\xff", 'file' => "a\n\x1b\u{202e}", 'line' => 3];
        $row = [
            'subject' => 'class:App\A', 'status' => 'finite', 'quality' => 'lower-bound', 'value' => 7,
            'join' => ['sites' => ['items' => [$site, $site], 'total' => 3, 'omitted' => 1]],
        ];
        $answer = QueryAnswer::metrics(self::HEADER + [
            'totals' => ['inconclusiveQuality' => ['unknown' => 1, 'lower-bound' => 2, 'saturated' => 3]],
            'join' => ['provisional' => true, 'directions' => ['items' => [], 'total' => 2, 'omitted' => 2, 'singletons' => 1]],
            'rows' => ['items' => [$row], 'total' => 4, 'omitted' => 3],
        ]);
        $json = json_decode($answer->render('json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('meta', $json);
        self::assertSame('fixed snapshot', $json['status']);
        self::assertFalse($json['complete']);
        self::assertSame('available', $json['measurement']['status']);
        $sites = $json['rows']['items'][0]['join']['sites'];
        self::assertSame([['%' => '%25%FF'], ['%' => '%25%FF']], array_column($sites['items'], 'target'));
        self::assertSame($site['file'], $sites['items'][0]['file']);
        $text = $answer->render('text');
        self::assertStringContainsString('directions: 0 of 2', $text);
        self::assertStringContainsString('singletons=1', $text);
        self::assertSame(2, substr_count($text, 'target={"%":"%25%FF"}'));
        self::assertSame(2, substr_count($text, 'file="a\n\u001b\u202e"'));
        foreach (['Incomplete analysis.', 'scope=narrowed', 'quality=lower-bound', 'provisional=true', 'inconclusiveQuality: unknown=1  lower-bound=2  saturated=3', 'sites omitted 1', 'directions omitted 2', 'rows omitted 3'] as $fact) {
            self::assertStringContainsString($fact, $text);
        }
    }
}
