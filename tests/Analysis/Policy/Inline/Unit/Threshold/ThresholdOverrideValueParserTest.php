<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Inline\Unit\Threshold;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Inline\Threshold\ThresholdOverrideValueParser;

#[CoversClass(ThresholdOverrideValueParser::class)]
final class ThresholdOverrideValueParserTest extends TestCase
{
    /** PHP 8.6 added the form feed to trim()'s default set; a directive must read alike on every runtime. */
    #[Test]
    public function itDoesNotTreatAFormFeedAsBlankOnAnyRuntime(): void
    {
        $parser = new ThresholdOverrideValueParser();

        self::assertNotNull($parser->parse('10'));
        self::assertNull($parser->parse("10\f"));
        self::assertNull($parser->parse("\f10"));
    }
}
