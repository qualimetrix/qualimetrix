<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Security\Unit\DirectSinks;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Security\DirectSinks\SecurityPatternCollector;
use Qualimetrix\Core\Ast\NameResolution;
use SplFileInfo;

#[CoversClass(SecurityPatternCollector::class)]
final class SecurityPatternCollectorTest extends TestCase
{
    private SecurityPatternCollector $collector;

    protected function setUp(): void
    {
        $this->collector = new SecurityPatternCollector();
    }

    #[Test]
    public function itReturnsCorrectName(): void
    {
        self::assertSame('security-pattern', $this->collector->getName());
    }

    #[Test]
    public function itProvidesExpectedMetrics(): void
    {
        $provides = $this->collector->provides();

        self::assertContains('security.sql_injection', $provides);
        self::assertContains('security.xss', $provides);
        self::assertContains('security.command_injection', $provides);
    }

    #[Test]
    public function itCollectsMultipleSecurityPatterns(): void
    {
        $code = <<<'PHP'
<?php
echo $_GET["name"];
exec($_POST["cmd"]);
$q = "SELECT * FROM t WHERE id = " . $_GET["id"];
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(1, $metrics->entryCount('security.xss'));
        self::assertSame(1, $metrics->entryCount('security.command_injection'));
        self::assertSame(1, $metrics->entryCount('security.sql_injection'));

        // Check line numbers
        $xssEntries = $metrics->entries('security.xss');
        self::assertSame(2, $xssEntries[0]['line']);

        $cmdEntries = $metrics->entries('security.command_injection');
        self::assertSame(3, $cmdEntries[0]['line']);

        $sqlEntries = $metrics->entries('security.sql_injection');
        self::assertSame(4, $sqlEntries[0]['line']);
    }

    #[Test]
    public function itProjectsTheResolvedReadNameRatherThanParsingTheContextText(): void
    {
        $metrics = $this->collectMetrics(<<<'PHP'
<?php
echo ${'_' . 'GET'}['name'];
exec($GLOBALS['_POST']['cmd']);
$q = "SELECT * FROM t WHERE id = " . $GLOBALS['_REQUEST']['id'];
PHP);

        self::assertSame('_GET', $metrics->entries('security.xss')[0]['superglobal']);
        self::assertSame('_POST', $metrics->entries('security.command_injection')[0]['superglobal']);
        self::assertSame('_REQUEST', $metrics->entries('security.sql_injection')[0]['superglobal']);
    }

    #[Test]
    public function itAssignsAPatternInsideAMethodToThatMethodWithoutSerializingContext(): void
    {
        $metrics = $this->collectMetrics('<?php namespace App; class Query { public function run(): void { echo $_GET["id"]; } }');
        $entry = $metrics->entries('security.xss')[0];

        self::assertSame('declaration', $entry['subjectKind']);
        self::assertSame('method', $entry['logicalKind']);
        self::assertSame('Query', $entry['class']);
        self::assertSame('run', $entry['member']);
        self::assertArrayNotHasKey('context', $entry);
    }

    #[Test]
    public function itCollectsWithNoFindings(): void
    {
        $code = <<<'PHP'
<?php
echo htmlspecialchars($_GET["name"]);
$name = "safe";
PHP;

        $metrics = $this->collectMetrics($code);

        self::assertSame(0, $metrics->entryCount('security.xss'));
        self::assertSame(0, $metrics->entryCount('security.command_injection'));
        self::assertSame(0, $metrics->entryCount('security.sql_injection'));
    }

    #[Test]
    public function itResetsState(): void
    {
        $code1 = '<?php echo $_GET["name"];';
        $this->collectMetrics($code1);

        $this->collector->reset();

        $code2 = '<?php echo "safe";';
        $metrics = $this->collectMetrics($code2);

        self::assertSame(0, $metrics->entryCount('security.xss'));
    }

    #[Test]
    public function itDeliberatelyDoesNotProvideCallableMetrics(): void
    {
        self::assertNotContains(\Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableMetricsProviderInterface::class, class_implements($this->collector));
    }

    private function collectMetrics(string $code): MetricBag
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $traverser = new NodeTraverser();
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser->addVisitor($registrar);
        $indexAwareVisitor = $this->collector->getVisitor();
        self::assertInstanceOf(DeclarationIndexAwareInterface::class, $indexAwareVisitor);
        $indexAwareVisitor->useDeclarationIndex($registrar->index());
        $traverser->addVisitor($this->collector->getVisitor());
        $traverser->traverse($ast);

        return $this->collector->collect(new SplFileInfo(__FILE__), $ast);
    }
}
