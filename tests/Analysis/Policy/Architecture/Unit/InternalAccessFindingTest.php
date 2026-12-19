<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Policy\Architecture\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\OccurrenceKey;
use Qualimetrix\Analysis\Finding\Contract\Severity;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessFinding;
use Qualimetrix\Analysis\Policy\Architecture\InternalAccess\InternalAccessOptions;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerMatch;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterion;
use Qualimetrix\Analysis\Policy\Architecture\Layer\MatchedCriterionKind;
use Qualimetrix\Analysis\Policy\Architecture\LayerEdge\LayerEdgeFinding;
use Qualimetrix\Analysis\Policy\Architecture\Observation\ForbiddenEdge;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;

#[CoversClass(InternalAccessFinding::class)]
#[CoversClass(LayerEdgeFinding::class)]
#[CoversClass(InternalAccessOptions::class)]
final class InternalAccessFindingTest extends TestCase
{
    #[Test]
    public function itCountsOwnedTargetsWithinEachViewAndKeysTheExactSourceIndependentlyOfTheProducerName(): void
    {
        $file = RelativePath::fromString('src/Client.php');
        $source = DeclarationPath::of(SymbolPath::forClass('App', 'Client'), $file, DeclarationOrdinal::fromRank(1));
        $target = SymbolPath::forClass('Lib', 'Storage');
        $builder = new InternalAccessFinding(
            edge: new ForbiddenEdge(
                dependency: Dependency::ofKind($source, new LogicalClassPath($target), DependencyType::New_, new Location($file, 42)),
                fromMatch: new LayerMatch('client', [new MatchedCriterion(MatchedCriterionKind::Pattern, 'App')], true),
                toMatch: new LayerMatch('library', [new MatchedCriterion(MatchedCriterionKind::Pattern, 'Lib')], true),
            ),
            ownedTargets: [
                MetricSubject::declaration(DeclarationPath::of($target, RelativePath::fromString('a.php'), DeclarationOrdinal::fromRank(0))),
                MetricSubject::declaration(DeclarationPath::of($target, RelativePath::fromString('b.php'), DeclarationOrdinal::fromRank(0))),
            ],
            ruleName: 'architecture.renamed',
            severity: Severity::Error,
            recommendation: 'Use the public API.',
        );

        $roles = $builder->toFindings('roles', 'View "roles": ');
        $subjects = $builder->toFindings('subjects', 'View "subjects": ');
        self::assertCount(2, $roles);
        self::assertCount(2, $subjects);
        self::assertSame($roles[0]->getFingerprint(), $roles[1]->getFingerprint());
        self::assertNotSame($roles[0]->getFingerprint(), $subjects[0]->getFingerprint());
        $finding = $roles[0];
        self::assertSame('roles', $finding->view());
        self::assertSame('architecture.renamed', $finding->code);
        self::assertSame(Severity::Error, $finding->severity);
        self::assertSame($source, $finding->subject->declarationPath());
        self::assertSame($target, $finding->dependencyTarget);
        self::assertSame(DependencyType::New_, $finding->dependencyType);
        self::assertTrue($finding->location->precise);
        self::assertSame(42, $finding->location->line);
        self::assertStringStartsWith('View "roles": Layer "client" depends on a class that layer "library" does not expose', $finding->message);
        self::assertSame(OccurrenceKey::semantic('architecture.internal-access', [
            'view' => 'roles',
            'source' => $source->toCanonical(),
            'target' => $target->toCanonical(),
            'type' => DependencyType::New_->value,
        ])->value, $finding->occurrenceKey?->value);
    }

    #[Test]
    public function itDefaultsToWarningAndHonoursItsOwnEnablementAndSeverity(): void
    {
        self::assertSame(Severity::Warning, (new InternalAccessOptions())->getSeverity(0));
        self::assertSame(Severity::Error, (new InternalAccessOptions(severity: Severity::Error))->getSeverity(0));
        self::assertNull((new InternalAccessOptions(enabled: false))->getSeverity(1));
    }
}
