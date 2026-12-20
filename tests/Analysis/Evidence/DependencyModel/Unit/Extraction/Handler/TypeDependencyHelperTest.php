<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\DependencyModel\Unit\Extraction\Handler;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyResolver;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\Handler\TypeDependencyHelper;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;

#[CoversClass(TypeDependencyHelper::class)]
final class TypeDependencyHelperTest extends TestCase
{
    private DependencyVisitor $visitor;
    private NodeTraverser $traverser;

    protected function setUp(): void
    {
        $resolver = new DependencyResolver();
        $this->visitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create(), $resolver);
        $this->traverser = new NodeTraverser();
        $this->traverser->addVisitor($this->visitor);
    }

    #[Test]
    public function itDoesNotProduceADependencyForTheSelfTypeHint(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class MyClass {
    public function create(): self {
        return new self();
    }
}
PHP;
        $deps = $this->analyze($code);

        // self should not produce a dependency like App\self
        self::assertCount(0, $deps);
    }

    #[Test]
    public function itDoesNotProduceADependencyForTheStaticTypeHint(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class MyClass {
    public static function create(): static {
        return new static();
    }
}
PHP;
        $deps = $this->analyze($code);

        self::assertCount(0, $deps);
    }

    #[Test]
    public function itDoesNotProduceAParentTypeHintDependencyBeyondTheExtendsEdge(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

use Vendor\BaseClass;

class MyClass extends BaseClass {
    public function getParent(): parent {
        return parent::create();
    }
}
PHP;
        $deps = $this->analyze($code);

        // Should only have the Extends dependency, not a "parent" type hint dependency
        $targets = array_map(static fn($d) => $d->targetLogical()->toString(), $deps);
        self::assertNotContains('App\\parent', $targets);
        self::assertNotContains('App\\static', $targets);
        self::assertNotContains('App\\self', $targets);
    }

    #[Test]
    public function itDoesNotProduceADependencyForSelfInAParameterTypeHint(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class MyClass {
    public function compare(self $other): bool {
        return true;
    }
}
PHP;
        $deps = $this->analyze($code);

        self::assertCount(0, $deps);
    }

    #[Test]
    public function itDoesNotProduceADependencyForSelfInAPropertyTypeHint(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

class MyClass {
    private ?self $instance = null;
}
PHP;
        $deps = $this->analyze($code);

        self::assertCount(0, $deps);
    }

    #[Test]
    public function itDoesNotProduceADependencyForSelfInAUnionType(): void
    {
        $code = <<<'PHP'
<?php
namespace App;

use Vendor\OtherClass;

class MyClass {
    public function test(): self|OtherClass {
        return $this;
    }
}
PHP;
        $deps = $this->analyze($code);

        // Should only have OtherClass dependency, not self
        $targets = array_map(static fn($d) => $d->targetLogical()->toString(), $deps);
        self::assertContains('Vendor\\OtherClass', $targets);
        self::assertNotContains('App\\self', $targets);
    }

    /**
     * @return array<\Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency>
     */
    private function analyze(string $code): array
    {
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);

        if ($ast === null) {
            return [];
        }

        NameResolution::resolve($ast);

        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $this->traverser = new NodeTraverser();
        $this->traverser->addVisitor($registrar);
        $this->traverser->addVisitor($this->visitor);
        $this->visitor->beginFile(RelativePath::fromString('test.php'), $registrar->index());
        $this->traverser->traverse($ast);

        return $this->visitor->dependencies();
    }
}
