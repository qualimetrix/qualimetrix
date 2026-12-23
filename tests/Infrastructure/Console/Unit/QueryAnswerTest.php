<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Console\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\ProductIdentity;
use Qualimetrix\Infrastructure\Console\Snapshot\Query\QueryAnswer;

#[CoversClass(QueryAnswer::class)]
final class QueryAnswerTest extends TestCase
{
    #[Test]
    public function itKeepsByteNamesDistinctFromLiteralEscapesAtEveryDepth(): void
    {
        $names = ['App\Subject', 'App\Café', 'App\%80%80', "App\\\x80\x80"];
        $fields = ['status' => 'fixed snapshot'];
        $answer = new QueryAnswer($fields, ['items' => [['chainStopsAt' => $names]]], true);
        $payload = json_decode($answer->render('json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame(ProductIdentity::meta($payload['meta']['timestamp']), $payload['meta']);
        self::assertSame(['App\Subject', 'App\Café', 'App\%80%80', ['%' => 'App\%80%80']], $payload['items'][0]['chainStopsAt']);
    }
}
