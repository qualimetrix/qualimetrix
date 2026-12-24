<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit\Layer\ClassContext;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\DependencyModel\UnplacedExternalClassSpelling;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypes;
use Qualimetrix\Analysis\Policy\Architecture\Contract\ExternalSupertypeSourceInterface;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\Ancestry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContext;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\DeclarationRelations;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(ClassContextFactory::class)]
#[CoversClass(DeclarationRelations::class)]
#[CoversClass(Ancestry::class)]
final class UnknownHeaderTest extends TestCase
{
    /**
     * Declared is not known: the graph names the class, and nobody stated what it extends.
     *
     * @param list<string> $interfaces
     */
    #[Test]
    #[TestWith([['App\Contract\Port', 'Lib\Marker']])]
    #[TestWith([['Lib\Marker', 'App\Contract\Port']])]
    public function itAsksNoSourceAboutADeclaredClassWithoutStatedFacts(array $interfaces): void
    {
        $source = $this->source([
            'Lib\Child' => new ExternalSupertypes(true, 'Lib\Child', ClassType::Class_, 'App\Base', $interfaces, ['App\Reusable'], false, false, null),
            'Lib\Marker' => new ExternalSupertypes(true, 'Lib\Marker', ClassType::Interface_, null, ['Stringable', 'App\Other\Port'], [], false, false, null),
        ]);
        $unstated = ['App\Base', 'App\Contract\Port', 'App\Reusable', 'App\Other\Port'];
        $paths = array_map(SymbolPath::fromClassFqn(...), [...$unstated, 'App\Stated']);
        $graph = (new DependencyGraphBuilder(new UnplacedExternalClassSpelling()))->build([], array_map(self::declaration(...), $paths))->graph;
        $factory = new ClassContextFactory(stated: ['App\Stated' => true]);
        $factory->bindExternalSupertypeSource($source);
        $factory->bindGraph($graph, $paths);

        $child = $factory->build(SymbolPath::fromClassFqn('Lib\Child'));
        $base = $factory->build(SymbolPath::fromClassFqn('App\Base'));
        $stated = $factory->build(SymbolPath::fromClassFqn('App\Stated'));

        self::assertSame([], array_values(array_filter($source->asked, static fn(string $class): bool => str_starts_with($class, 'App\\'))));
        self::assertSame(['App\Base'], $child->ancestryCuts['parentChain']);
        self::assertEqualsCanonicalizing(['App\Base', 'App\Contract\Port', 'App\Other\Port'], $child->ancestryCuts['interfaces']);
        self::assertTrue($this->isOpen($base));
        self::assertFalse($base->declarationAnalysed);
        self::assertFalse($this->isOpen($stated));
        self::assertTrue($stated->declarationAnalysed);
    }

    private static function declaration(SymbolPath $path): ClassLikeDeclaration
    {
        return ClassLikeDeclaration::of(DeclarationPath::of($path, RelativePath::fromString('case.php'), DeclarationOrdinal::fromWire(0)), ClassType::Class_, false, false);
    }

    private function isOpen(ClassContext $context): bool
    {
        return !$context->parentChainKnown() && !$context->interfacesKnown();
    }

    /**
     * @param array<string, ExternalSupertypes> $facts
     *
     * @return ExternalSupertypeSourceInterface&object{asked: list<string>}
     */
    private function source(array $facts): ExternalSupertypeSourceInterface
    {
        return new class ($facts) implements ExternalSupertypeSourceInterface {
            /** @var list<string> */
            public array $asked = [];

            /** @param array<string, ExternalSupertypes> $facts */
            public function __construct(private readonly array $facts) {}

            public function isConfigured(): bool
            {
                return true;
            }

            public function supertypesOf(string $fqcn): ExternalSupertypes
            {
                $this->asked[] = $fqcn;

                return $this->facts[$fqcn] ?? ExternalSupertypes::notPlaced();
            }
        };
    }
}
