<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\Measurement\Unit;

use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\Complexity\Cognitive\CognitiveComplexityVisitor;
use Qualimetrix\Analysis\Evidence\Complexity\Cyclomatic\CyclomaticComplexityVisitor;
use Qualimetrix\Analysis\Evidence\Complexity\Npath\NpathComplexityVisitor;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyResolver;
use Qualimetrix\Analysis\Evidence\DependencyModel\Extraction\DependencyVisitor;
use Qualimetrix\Analysis\Evidence\Design\TypeCoverage\TypeCoverageVisitor;
use Qualimetrix\Analysis\Evidence\Maintainability\Halstead\HalsteadVisitor;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationIndexAwareInterface;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Infrastructure\Ast\DocumentedTypeSyntaxFactory;

/**
 * Regression tests for anonymous class context handling in visitors.
 *
 * An anonymous class nested inside an outer method must not leak its lexical
 * scope. Leaving it restores the outer class so subsequent methods retain the
 * correct logical and declaration identities.
 */
#[Group('regression')]
final class AnonymousClassContextRegressionTest extends TestCase
{
    private function getFixtureCode(): string
    {
        return (string) file_get_contents(\dirname(__DIR__) . '/Fixtures/AnonymousClassContext.php');
    }

    private function parseAndTraverse(NodeVisitorAbstract $visitor): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($this->getFixtureCode()) ?? [];
        NameResolution::resolve($ast);

        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser = new NodeTraverser();
        $traverser->addVisitor($registrar);
        if ($visitor instanceof DeclarationIndexAwareInterface) {
            $visitor->useDeclarationIndex($registrar->index());
        }
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);
    }

    // ──────────────────────────────────────────────────────────────────
    // CyclomaticComplexityVisitor
    // ──────────────────────────────────────────────────────────────────

    #[Test]
    public function itKeepsTheCyclomaticVisitorsClassContextAfterAnAnonymousClass(): void
    {
        $visitor = new CyclomaticComplexityVisitor();
        $this->parseAndTraverse($visitor);

        $methods = $visitor->getCallablesWithMetrics(RelativePath::fromString('src/Fixture.php'));
        $afterAnonymous = $this->findMethodByName($methods, 'afterAnonymous');

        self::assertNotNull($afterAnonymous, 'afterAnonymous method should be found');
        self::assertSame(
            'OuterClass',
            $afterAnonymous->lexicalClassContext?->logical->type,
            'afterAnonymous should belong to OuterClass, not null (anonymous class leaked scope)',
        );
    }

    #[Test]
    public function itKeepsTheCorrectFqnInCyclomaticComplexitiesAfterAnAnonymousClass(): void
    {
        $visitor = new CyclomaticComplexityVisitor();
        $this->parseAndTraverse($visitor);

        $complexities = $visitor->getComplexities();

        // The FQN should include OuterClass, not be "::afterAnonymous"
        self::assertArrayHasKey(
            'App\Service\OuterClass::afterAnonymous',
            $complexities,
            'afterAnonymous should have FQN with OuterClass',
        );

        // CCN = 1 (base) + 1 (if) = 2
        self::assertSame(2, $complexities['App\Service\OuterClass::afterAnonymous']);
    }

    #[Test]
    public function itLeavesTheMethodBeforeTheAnonymousClassUnaffected(): void
    {
        $visitor = new CyclomaticComplexityVisitor();
        $this->parseAndTraverse($visitor);

        $complexities = $visitor->getComplexities();

        self::assertArrayHasKey(
            'App\Service\OuterClass::beforeAnonymous',
            $complexities,
            'beforeAnonymous should have correct FQN',
        );
        self::assertSame(1, $complexities['App\Service\OuterClass::beforeAnonymous']);
    }

    // ──────────────────────────────────────────────────────────────────
    // NpathComplexityVisitor
    // ──────────────────────────────────────────────────────────────────

    #[Test]
    public function itKeepsTheNpathVisitorsClassContextAfterAnAnonymousClass(): void
    {
        $visitor = new NpathComplexityVisitor();
        $this->parseAndTraverse($visitor);

        $methods = $visitor->getCallablesWithMetrics(RelativePath::fromString('src/Fixture.php'));
        $afterAnonymous = $this->findMethodByName($methods, 'afterAnonymous');

        self::assertNotNull($afterAnonymous, 'afterAnonymous method should be found');
        self::assertSame(
            'OuterClass',
            $afterAnonymous->lexicalClassContext?->logical->type,
            'afterAnonymous should belong to OuterClass, not null (anonymous class leaked scope)',
        );
    }

    #[Test]
    public function itKeepsTheCorrectFqnInNpathAfterAnAnonymousClass(): void
    {
        $visitor = new NpathComplexityVisitor();
        $this->parseAndTraverse($visitor);

        $npath = $visitor->getNpath();

        self::assertArrayHasKey(
            'App\Service\OuterClass::afterAnonymous',
            $npath,
            'afterAnonymous should have FQN with OuterClass',
        );

        // NPath: NPath(cond: 0) + NPath(then: 1) + 1 (skip-path) = 2
        self::assertSame(2, $npath['App\Service\OuterClass::afterAnonymous']);
    }

    // ──────────────────────────────────────────────────────────────────
    // HalsteadVisitor
    // ──────────────────────────────────────────────────────────────────

    #[Test]
    public function itKeepsTheHalsteadVisitorsClassContextAfterAnAnonymousClass(): void
    {
        $visitor = new HalsteadVisitor();
        $this->parseAndTraverse($visitor);

        $methods = $visitor->getCallablesWithMetrics(RelativePath::fromString('src/Fixture.php'));
        $afterAnonymous = $this->findMethodByName($methods, 'afterAnonymous');

        self::assertNotNull($afterAnonymous, 'afterAnonymous method should be found');
        self::assertSame(
            'OuterClass',
            $afterAnonymous->lexicalClassContext?->logical->type,
            'afterAnonymous should belong to OuterClass, not null (anonymous class leaked scope)',
        );
    }

    #[Test]
    public function itKeepsTheCorrectFqnInHalsteadMetricsAfterAnAnonymousClass(): void
    {
        $visitor = new HalsteadVisitor();
        $this->parseAndTraverse($visitor);

        $metrics = $visitor->getMetrics();

        self::assertArrayHasKey(
            'App\Service\OuterClass::afterAnonymous',
            $metrics,
            'afterAnonymous should have FQN with OuterClass',
        );
    }

    // ──────────────────────────────────────────────────────────────────
    // CognitiveComplexityVisitor
    // ──────────────────────────────────────────────────────────────────

    #[Test]
    public function itKeepsTheCognitiveVisitorsClassContextAfterAnAnonymousClass(): void
    {
        $visitor = new CognitiveComplexityVisitor();
        $this->parseAndTraverse($visitor);

        $methods = $visitor->getCallablesWithMetrics(RelativePath::fromString('src/Fixture.php'));
        $afterAnonymous = $this->findMethodByName($methods, 'afterAnonymous');

        self::assertNotNull($afterAnonymous, 'afterAnonymous method should be found');
        self::assertSame(
            'OuterClass',
            $afterAnonymous->lexicalClassContext?->logical->type,
            'afterAnonymous should belong to OuterClass, not null (anonymous class leaked scope)',
        );
    }

    #[Test]
    public function itKeepsTheCorrectFqnInCognitiveComplexitiesAfterAnAnonymousClass(): void
    {
        $visitor = new CognitiveComplexityVisitor();
        $this->parseAndTraverse($visitor);

        $complexities = $visitor->getComplexities();

        self::assertArrayHasKey(
            'App\Service\OuterClass::afterAnonymous',
            $complexities,
            'afterAnonymous should have FQN with OuterClass',
        );

        // Cognitive: +1 for the if statement
        self::assertSame(1, $complexities['App\Service\OuterClass::afterAnonymous']);
    }

    // ──────────────────────────────────────────────────────────────────
    // TypeCoverageVisitor
    // ──────────────────────────────────────────────────────────────────

    #[Test]
    public function itKeepsTypeCoverageAttributedToTheOuterClassAfterAnAnonymousClass(): void
    {
        $visitor = new TypeCoverageVisitor();
        $this->parseAndTraverse($visitor);

        $classInfos = $visitor->getClassInfos();

        self::assertCount(1, $classInfos, 'Only the named outer class should be tracked');
        $position = array_key_first($classInfos);
        self::assertSame('App\Service', $classInfos[$position]['namespace']);
        self::assertSame('OuterClass', $classInfos[$position]['class']);

        $typeInfo = $visitor->getClassTypeInfo();
        self::assertArrayHasKey(
            $position,
            $typeInfo,
            'OuterClass type info should be present',
        );

        // OuterClass has 3 named methods with return types:
        // beforeAnonymous(): void, methodWithAnonymous(): void, afterAnonymous(): int
        // All have return type declarations
        self::assertSame(3, $typeInfo[$position]['returnTotal']);
        self::assertSame(3, $typeInfo[$position]['returnTyped']);
    }

    // ──────────────────────────────────────────────────────────────────
    // DependencyVisitor
    // ──────────────────────────────────────────────────────────────────

    #[Test]
    public function itAttributesDependenciesToTheOuterClassAcrossAnAnonymousClass(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Service;

use App\Repository\UserRepository;
use App\Entity\User;

class OuterClass
{
    public function beforeAnonymous(): void
    {
        $repo = new UserRepository();
    }

    public function methodWithAnonymous(): void
    {
        $handler = new class {
            public function innerMethod(): void
            {
                if (true) {
                    echo 'inner';
                }
            }
        };
    }

    public function afterAnonymous(): void
    {
        $user = new User();
    }
}
PHP;

        $resolver = new DependencyResolver();
        $visitor = new DependencyVisitor(DocumentedTypeSyntaxFactory::create(), $resolver);

        $parser = (new ParserFactory())->createForHostVersion();
        $ast = $parser->parse($code) ?? [];
        NameResolution::resolve($ast);

        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $traverser = new NodeTraverser();
        $traverser->addVisitor($registrar);
        $traverser->addVisitor($visitor);
        $visitor->beginFile(RelativePath::fromString('test.php'), $registrar->index());
        $traverser->traverse($ast);

        $deps = $visitor->dependencies();

        // Filter dependencies from OuterClass
        $outerDeps = array_filter(
            $deps,
            static fn($dep) => $dep->sourceLogical()->toString() === 'App\Service\OuterClass',
        );

        // Both UserRepository (beforeAnonymous) and User (afterAnonymous)
        // should be attributed to OuterClass
        $targetClasses = array_map(
            static fn($dep) => $dep->targetLogical()->toString(),
            array_values($outerDeps),
        );

        self::assertContains(
            'App\Repository\UserRepository',
            $targetClasses,
            'UserRepository dependency should be attributed to OuterClass',
        );
        self::assertContains(
            'App\Entity\User',
            $targetClasses,
            'User dependency should be attributed to OuterClass (after anonymous class)',
        );
    }

    // ──────────────────────────────────────────────────────────────────
    // Helpers
    // ──────────────────────────────────────────────────────────────────

    /**
     * @param list<\Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics> $methods
     */
    private function findMethodByName(array $methods, string $name): ?\Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics
    {
        foreach ($methods as $method) {
            if ($method->declarationPath->logical->member === $name) {
                return $method;
            }
        }

        return null;
    }
}
