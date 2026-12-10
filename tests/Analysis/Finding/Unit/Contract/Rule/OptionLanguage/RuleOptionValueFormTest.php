<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Finding\Unit\Contract\Rule\OptionLanguage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Finding\Contract\Rule\OptionLanguage\RuleOptionValueForm;

#[CoversClass(RuleOptionValueForm::class)]
final class RuleOptionValueFormTest extends TestCase
{
    /** PHP 8.6 added the form feed to trim()'s default set; the editor schema keeps it non-blank. */
    #[Test]
    public function itAcceptsAFormFeedAsNonEmptyTextOnEveryRuntime(): void
    {
        self::assertTrue(RuleOptionValueForm::NonEmptyText->accepts("\f"));
        self::assertFalse(RuleOptionValueForm::NonEmptyText->accepts(" \t"));
        self::assertSame('a string', RuleOptionValueForm::describeWritten("\f"));
    }
}
