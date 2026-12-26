<?php

declare(strict_types=1);

namespace Qualimetrix\ManualPublication\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\ManualPublication\SiteAnchors;

#[CoversClass(SiteAnchors::class)]
final class SiteAnchorsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'qmx-site-');
        self::assertIsString($directory);
        unlink($directory);
        mkdir($directory . '/rules/size', 0o777, true);
        file_put_contents($directory . '/rules/index.html', '<h1 id="rules">Rules</h1>');
        file_put_contents($directory . '/rules/size/index.html', '<h1 id="size">Size</h1><p id="x"></p><h2 id="limits">Limits</h2><h2 class="note" id="limits_1">Limits</h2>');
        $this->directory = $directory;
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/rules/size/index.html');
        unlink($this->directory . '/rules/index.html');
        rmdir($this->directory . '/rules/size');
        rmdir($this->directory . '/rules');
        rmdir($this->directory);
    }

    #[Test]
    public function itAcceptsTheAnchorsOfTheSite(): void
    {
        self::assertSame([], new SiteAnchors($this->directory)->problems([
            'rules/index.md' => ['rules'],
            'rules/size.md' => ['size', 'limits', 'limits_1'],
        ]));
    }

    #[Test]
    public function itNamesThePageThatIsReadDifferentlyOrMissing(): void
    {
        self::assertSame(
            [
                'rules/size.md: headings are not read as on the site, starting at #limits_1',
                'rules/none.md: the site has no page to compare the headings with',
            ],
            new SiteAnchors($this->directory)->problems(['rules/size.md' => ['size', 'limits'], 'rules/none.md' => []]),
        );
    }
}
