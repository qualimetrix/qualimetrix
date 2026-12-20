<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Formatter;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Reporting\Contract\Formatting\FormatOptionKeysInterface;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\FormatterInterface;
use Qualimetrix\Reporting\Contract\Formatting\GroupBy;
use Qualimetrix\Reporting\Contract\Report\Report;
use Qualimetrix\Reporting\Formatter\FormatterRegistry;
use Qualimetrix\Reporting\Publication\FormattedReport;
use Qualimetrix\Reporting\Publication\PublicationKind;

#[CoversClass(FormatterRegistry::class)]
final class FormatterRegistryTest extends TestCase
{
    #[Test]
    public function itHasNoFormattersWhenEmpty(): void
    {
        $registry = new FormatterRegistry();

        self::assertSame([], $registry->getAvailableNames());
    }

    #[Test]
    public function itAddsFormatterOnRegister(): void
    {
        $formatter = $this->createMockFormatter('text');
        $registry = new FormatterRegistry();
        $registry->register($formatter);

        self::assertTrue($registry->has('text'));
        self::assertSame(['text'], $registry->getAvailableNames());
    }

    #[Test]
    public function itAcceptsIterableOfFormattersInConstructor(): void
    {
        $text = $this->createMockFormatter('text');
        $json = $this->createMockFormatter('json');

        $registry = new FormatterRegistry([$text, $json]);

        self::assertTrue($registry->has('text'));
        self::assertTrue($registry->has('json'));
        self::assertSame(['json', 'text'], $registry->getAvailableNames());
    }

    #[Test]
    public function itReturnsRegisteredFormatterOnGet(): void
    {
        $formatter = $this->createMockFormatter('text');
        $registry = new FormatterRegistry([$formatter]);

        self::assertSame($formatter, $registry->get('text'));
    }

    #[Test]
    public function itThrowsExceptionForUnknownFormatterOnGet(): void
    {
        $registry = new FormatterRegistry();

        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('Formatter "unknown" not found. Available formatters: none');

        $registry->get('unknown');
    }

    #[Test]
    public function itIncludesAvailableFormattersInExceptionMessage(): void
    {
        $text = $this->createMockFormatter('text');
        $json = $this->createMockFormatter('json');
        $registry = new FormatterRegistry([$text, $json]);

        self::expectException(InvalidArgumentException::class);
        self::expectExceptionMessage('Formatter "xml" not found. Available formatters: text, json');

        $registry->get('xml');
    }

    #[Test]
    public function itReturnsFalseForUnregisteredFormatter(): void
    {
        $registry = new FormatterRegistry();

        self::assertFalse($registry->has('text'));
    }

    #[Test]
    public function itReturnsSortedListOfAvailableNames(): void
    {
        $xml = $this->createMockFormatter('xml');
        $json = $this->createMockFormatter('json');
        $text = $this->createMockFormatter('text');
        $checkstyle = $this->createMockFormatter('checkstyle');

        $registry = new FormatterRegistry([$xml, $json, $text, $checkstyle]);

        self::assertSame(['checkstyle', 'json', 'text', 'xml'], $registry->getAvailableNames());
    }

    #[Test]
    public function itOverwritesExistingFormatterOnRegister(): void
    {
        $first = $this->createMockFormatter('text', 'first');
        $second = $this->createMockFormatter('text', 'second');

        $registry = new FormatterRegistry([$first]);
        $registry->register($second);

        $formatter = $registry->get('text');
        $report = new Report(
            fileNamespaces: \Qualimetrix\Analysis\Evidence\Measurement\Contract\FileNamespaceIndex::fromRepository(null),
            findings: [],
            filesAnalyzed: 0,
            filesSkipped: 0,
            duration: 0.0,
        );

        self::assertSame('second', $formatter->format($report, new FormatterContext())->body);
    }

    #[Test]
    public function itDeclaresNoFormatOptionKeysWhenNoFormatterReadsAny(): void
    {
        $registry = new FormatterRegistry([$this->createMockFormatter('text')]);

        self::assertSame([], $registry->declaredFormatOptionKeys());
    }

    #[Test]
    public function itUnitesFormatOptionKeysAcrossFormattersWithoutRepeatingASharedOne(): void
    {
        $registry = new FormatterRegistry([
            $this->createKeyDeclaringFormatter('json', ['top', 'violations']),
            $this->createKeyDeclaringFormatter('summary', ['top', 'rank-by']),
            $this->createMockFormatter('checkstyle'),
        ]);

        self::assertSame(['rank-by', 'top', 'violations'], $registry->declaredFormatOptionKeys());
    }

    /** @param list<string> $keys */
    private function createKeyDeclaringFormatter(string $name, array $keys): FormatterInterface
    {
        return new class ($name, $keys) implements FormatterInterface, FormatOptionKeysInterface {
            /** @param list<string> $keys */
            public function __construct(
                private readonly string $name,
                private readonly array $keys,
            ) {}

            public function format(Report $report, FormatterContext $context): FormattedReport
            {
                return new FormattedReport('');
            }

            public function needsMetrics(): bool
            {
                return true;
            }

            public function publicationKind(): PublicationKind
            {
                return PublicationKind::Prose;
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getDefaultGroupBy(): GroupBy
            {
                return GroupBy::None;
            }

            public function formatOptionKeys(): array
            {
                return $this->keys;
            }
        };
    }

    private function createMockFormatter(string $name, string $output = ''): FormatterInterface
    {
        return new class ($name, $output) implements FormatterInterface {
            public function __construct(
                private readonly string $name,
                private readonly string $output,
            ) {}

            public function format(Report $report, FormatterContext $context): FormattedReport
            {
                return new FormattedReport($this->output);
            }

            public function needsMetrics(): bool
            {
                return true;
            }

            public function publicationKind(): PublicationKind
            {
                return PublicationKind::Prose;
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getDefaultGroupBy(): GroupBy
            {
                return GroupBy::None;
            }
        };
    }
}
