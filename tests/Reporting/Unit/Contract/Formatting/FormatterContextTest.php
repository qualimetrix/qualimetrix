<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Reporting\Unit\Contract\Formatting;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Reporting\Contract\Formatting\FormatterContext;
use Qualimetrix\Reporting\Contract\Formatting\ReportRunFacts;

#[CoversClass(FormatterContext::class)]
final class FormatterContextTest extends TestCase
{
    #[Test]
    public function itPreservesVerboseThroughDetailCopies(): void
    {
        self::assertFalse((new FormatterContext())->verbose);
        $context = new FormatterContext(verbose: true);
        self::assertSame($context, $context->withDetailLimit(null));
        self::assertTrue($context->withDetailLimit(5)->verbose);
        self::assertTrue($context->withDetail(true)->withDetail(false)->verbose);
    }

    #[Test]
    public function itHasNullDefaultFilterValues(): void
    {
        $context = new FormatterContext();

        self::assertNull($context->namespace);
        self::assertNull($context->class);
    }

    #[Test]
    public function itStoresNamespaceFilter(): void
    {
        $context = new FormatterContext(namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\Service'));

        self::assertSame('subtree:App\Service', $context->namespaceDisplay());
        self::assertNull($context->class);
    }

    #[Test]
    public function itStoresClassFilter(): void
    {
        $context = new FormatterContext(class: 'App\Service\UserService');

        self::assertNull($context->namespace);
        self::assertSame('App\Service\UserService', $context->class);
    }

    #[Test]
    public function itRendersRelativePathAsItsWireString(): void
    {
        $context = new FormatterContext(basePath: '/home/user/project');

        self::assertSame('src/Foo.php', $context->relativizePath(RelativePath::fromString('src/Foo.php')));
    }

    #[Test]
    public function itReturnsEmptyStringForNullPath(): void
    {
        // Location::$file is ?RelativePath after ADR 0015 Phase 1a; null means
        // architectural findings not tied to a file. Formatters carry the
        // sentinel ('[project]', '_project', etc.) at the call site, so the
        // boundary value here is always the empty string.
        $context = new FormatterContext(basePath: '/home/user/project');

        self::assertSame('', $context->relativizePath(null));
    }

    #[Test]
    public function itIgnoresBasePathWhenRenderingRelativePath(): void
    {
        // After ADR 0015 Phase 1a, RelativePath is project-relative by
        // construction. basePath is retained only for SARIF's %SRCROOT% URI
        // builder and must not affect path rendering here.
        $emptyBase = new FormatterContext(basePath: '');
        $withBase = new FormatterContext(basePath: '/home/user/project');
        $path = RelativePath::fromString('src/Foo.php');

        self::assertSame('src/Foo.php', $emptyBase->relativizePath($path));
        self::assertSame('src/Foo.php', $withBase->relativizePath($path));
    }

    #[Test]
    public function itDisablesDetailWhenLimitIsNull(): void
    {
        $context = new FormatterContext();

        self::assertFalse($context->isDetailEnabled());
    }

    #[Test]
    public function itEnablesDetailWhenLimitIsZero(): void
    {
        $context = new FormatterContext(detailLimit: 0);

        self::assertTrue($context->isDetailEnabled());
    }

    #[Test]
    public function itEnablesDetailWhenLimitIsPositive(): void
    {
        $context = new FormatterContext(detailLimit: 200);

        self::assertTrue($context->isDetailEnabled());
    }

    #[Test]
    public function itSetsLimitToZeroWhenDetailIsTrue(): void
    {
        $context = new FormatterContext();
        $result = $context->withDetail(true);

        self::assertSame(0, $result->detailLimit);
    }

    #[Test]
    public function itSetsLimitToNullWhenDetailIsFalse(): void
    {
        $context = new FormatterContext(detailLimit: 100);
        $result = $context->withDetail(false);

        self::assertNull($result->detailLimit);
    }

    #[Test]
    public function itPreservesOtherFieldsWhenChangingDetailLimit(): void
    {
        $context = new FormatterContext(
            useColor: false,
            groupBy: \Qualimetrix\Reporting\Contract\Formatting\GroupBy::File,
            basePath: '/project',
            run: new ReportRunFacts(scopedReporting: true, hasDeclaredLayers: true),
            namespace: \Qualimetrix\Tests\Core\Unit\Pattern\NamespacePatternStub::subtree('App\\Service'),
            class: 'App\\Service\\UserService',
            terminalWidth: 120,
            detailLimit: null,
            isGroupByExplicit: true,
        );

        $result = $context->withDetailLimit(50);

        self::assertSame(50, $result->detailLimit);
        self::assertFalse($result->useColor);
        self::assertSame(\Qualimetrix\Reporting\Contract\Formatting\GroupBy::File, $result->groupBy);
        self::assertSame('/project', $result->basePath);
        self::assertTrue($result->run->scopedReporting);
        self::assertTrue($result->run->hasDeclaredLayers);
        self::assertSame('subtree:App\\Service', $result->namespaceDisplay());
        self::assertSame('App\\Service\\UserService', $result->class);
        self::assertSame(120, $result->terminalWidth);
        self::assertTrue($result->isGroupByExplicit);
    }
}
