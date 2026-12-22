<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassContext\ClassContextFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\ClassSet;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerPolicy;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MembershipSpec;
use Qualimetrix\Analysis\Policy\Architecture\LayerAssignment\LayerAssignmentProjection;
use Qualimetrix\Analysis\Policy\Architecture\View\CoverageMode;
use Qualimetrix\Analysis\Policy\Architecture\View\NamedView;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewDefinition;
use Qualimetrix\Analysis\Policy\Architecture\View\ViewSet;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Tests\Analysis\Evidence\CircularDependency\Support\AdjacencyGraphBuilder;

#[CoversClass(LayerAssignmentProjection::class)]
final class LayerAssignmentProjectionTest extends TestCase
{
    #[Test]
    public function itDistinguishesObservedAndUnknownSubjectsWithoutConfiguredViews(): void
    {
        $classes = [SymbolPath::forClass('App', 'Known')];
        $contexts = new ClassContextFactory();
        $contexts->bindGraph(AdjacencyGraphBuilder::empty(), $classes);
        $views = new ViewSet([]);
        $projection = new LayerAssignmentProjection($views, new ClassSet($classes, $contexts));
        $known = $projection->inspect(SymbolPath::forClass('app', 'known'), true);
        $unknown = $projection->inspect(SymbolPath::forClass('App', 'Other'), true);

        self::assertSame('App\\Known', $known->declaredSpelling);
        self::assertFalse($known->edgeEndOnly);
        self::assertTrue($known->policyDisabled);
        self::assertSame([], $known->byView);
        self::assertNull($unknown->declaredSpelling);
        self::assertSame([], $unknown->byView);
    }

    #[Test]
    public function itResolvesTheObservedSpellingIndependentlyInEveryView(): void
    {
        $classes = [SymbolPath::forClass('App', 'Known')];
        $contexts = new ClassContextFactory();
        $contexts->bindGraph(AdjacencyGraphBuilder::empty(), $classes);
        $views = [];
        foreach (['roles' => 'App\\**', 'contexts' => 'Other\\**'] as $name => $pattern) {
            $layer = new LayerDefinition('shared', new MembershipSpec(patterns: [$pattern]));
            $views[] = new ViewDefinition(
                new LayerRegistry([$layer], $contexts),
                new LayerPolicy([]),
                CoverageMode::Ignore,
                named: new NamedView($name),
            );
        }

        $subject = SymbolPath::forClass('app', 'known');
        $projection = new LayerAssignmentProjection(new ViewSet($views), new ClassSet($classes, $contexts));
        $result = $projection->inspect($subject, false);
        self::assertSame(['roles', 'contexts'], array_keys($result->byView));
        self::assertSame('shared', $result->byView['roles']->matches[0]->layerName);
        self::assertSame([], $result->byView['contexts']->matches);
    }
}
