<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Infrastructure\Parallel\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyType;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\CallableWithMetrics;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Finding\Contract\Control\ControlScope;
use Qualimetrix\Analysis\Finding\Contract\Location;
use Qualimetrix\Analysis\Finding\Contract\Threshold\ThresholdOverride;
use Qualimetrix\Analysis\Finding\RuleConfiguration\OptionForms\RuleOptionDocumentForms;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DeclarationBinding;
use Qualimetrix\Analysis\Policy\Inline\Contract\Directive\DeclarationReach;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\Suppression;
use Qualimetrix\Analysis\Policy\Inline\Contract\Suppression\SuppressionType;
use Qualimetrix\Analysis\Policy\Inline\Contract\Threshold\ThresholdDiagnostic;
use Qualimetrix\Analysis\Run\Collection\MatchedSourceVersion;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingFailureKind;
use Qualimetrix\Analysis\Run\Contract\Collection\FileProcessingResult;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceRequest;
use Qualimetrix\Analysis\Run\Contract\Collection\SuccessfulFileProcessing;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Path\RelativePath;
use Qualimetrix\Core\Symbol\CallableKind;
use Qualimetrix\Core\Symbol\ClassType;
use Qualimetrix\Core\Symbol\DeclarationOrdinal;
use Qualimetrix\Core\Symbol\DeclarationPath;
use Qualimetrix\Core\Symbol\LogicalClassPath;
use Qualimetrix\Core\Symbol\MetricSubject;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\Git\Comparison\BlobVersion;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerComposition;
use Qualimetrix\Infrastructure\Parallel\Bootstrap\WorkerSettings;
use Qualimetrix\Infrastructure\Parallel\FileProcessingTask;
use ReflectionProperty;

/**
 * Pins serialization round-trip stability for the worker-IPC types that carry
 * path value objects. The VO wire format is `['value' => string]`, so renaming
 * a private property would break IPC unnoticed without this guard.
 *
 * Replaces the brittle `@requires extension parallel` integration tests with
 * pure PHP serialize / igbinary_serialize round-trips that can run on any
 * CI matrix.
 */
#[CoversClass(FileProcessingTask::class)]
#[CoversClass(FileProcessingResult::class)]
final class FileProcessingResultWireFormatTest extends TestCase
{
    private const string TRAVERSAL_PARTICIPANT_CLASS = 'Qualimetrix\\Analysis\\Evidence\\DependencyModel\\Extraction\\DependencyVisitor';

    #[Test]
    public function itRoundTripsFileProcessingTaskViaPhpSerialize(): void
    {
        $settings = new WorkerSettings(
            projectRoot: AbsolutePath::fromString('/tmp'),
            documentForms: new RuleOptionDocumentForms(),
            composition: new WorkerComposition([], self::TRAVERSAL_PARTICIPANT_CLASS),
            cacheDir: AbsolutePath::fromString('/tmp/cache'),
        );

        $version = new BlobVersion(str_repeat('b', 40));
        $path = AbsolutePath::fromString('/tmp/x.php');
        $request = new SourceRequest($version);
        $payload = serialize(new FileProcessingTask($path, $settings, '256M', $request));
        $ordinary = serialize(new FileProcessingTask($path, $settings, '256M'));
        self::assertStringNotContainsString($version->key(), $ordinary);
        self::assertStringNotContainsString(SourceRequest::class, $ordinary);

        // Pin the VO wire shape: AbsolutePath / RelativePath serialize as
        // ['value' => '...'] via __serialize. Renaming the private property
        // would silently break IPC without this assertion.
        self::assertStringContainsString('"value"', $payload);

        $restored = unserialize($payload);

        self::assertInstanceOf(FileProcessingTask::class, $restored);
        self::assertEquals($request, (new ReflectionProperty($restored, 'request'))->getValue($restored));

        $filePathProperty = new ReflectionProperty($restored, 'filePath');
        $filePath = $filePathProperty->getValue($restored);
        self::assertInstanceOf(AbsolutePath::class, $filePath);
        self::assertSame('/tmp/x.php', $filePath->value());

        // Round-trip projectRoot + cacheDir
        $inputs = (new ReflectionProperty($restored, 'settings'))->getValue($restored);
        self::assertInstanceOf(WorkerSettings::class, $inputs);
        self::assertSame('/tmp', $inputs->projectRoot->value());
        self::assertSame('/tmp/cache', $inputs->cacheDir?->value());
        self::assertSame(self::TRAVERSAL_PARTICIPANT_CLASS, $inputs->composition->dependencyTraversalParticipantClass);
    }

    #[Test]
    public function itRoundTripsFileProcessingResultSuccessViaPhpSerialize(): void
    {
        $path = RelativePath::fromString('src/X.php');
        $classDeclaration = DeclarationPath::of(SymbolPath::forClass('One', 'Thing'), $path, DeclarationOrdinal::fromRank(0));
        $subject = MetricSubject::declaration($classDeclaration);
        $callable = new CallableWithMetrics(
            DeclarationPath::of(SymbolPath::forMethod('One', 'Thing', 'run'), $path, DeclarationOrdinal::fromRank(0)),
            17,
            CallableKind::Method,
            null,
            null,
            DeclarationPath::of(SymbolPath::forClass('One', 'Thing'), DeclarationPath::of(SymbolPath::forMethod('One', 'Thing', 'run'), $path, DeclarationOrdinal::fromRank(0))->file, DeclarationOrdinal::fromRank(0)),
            MetricBag::fromArray(['complexity.ccn' => 2]),
            17,
        );
        $dependency = Dependency::ofClassLike(
            DeclarationPath::of(SymbolPath::forClass('One', 'Thing'), $path, DeclarationOrdinal::fromRank(0)),
            new LogicalClassPath(SymbolPath::forClass('Two', 'Port')),
            DependencyType::Implements,
            new Location($path, 11),
            true,
            false,
        );
        $interfaceParent = Dependency::ofClassLike(
            DeclarationPath::of(SymbolPath::forClass('One', 'Contract'), $path, DeclarationOrdinal::fromRank(0)),
            new LogicalClassPath(SymbolPath::forClass('Two', 'Port')),
            DependencyType::Extends,
            new Location($path, 13),
            false,
            true,
        );
        $documented = Dependency::ofKind(
            DeclarationPath::of(SymbolPath::forClass('One', 'Thing'), $path, DeclarationOrdinal::fromRank(1)),
            new LogicalClassPath(SymbolPath::forClass('Two', 'Port')),
            DependencyType::Docblock,
            new Location($path, 37),
        );
        $suppression = new Suppression(
            'complexity',
            'fixture',
            12,
            SuppressionType::Symbol,
            position: 23,
            binding: new DeclarationBinding($subject, ControlScope::Class_, DeclarationReach::whole(40, 'class One\\Thing')),
        );
        $override = new ThresholdOverride('complexity.ccn', 10, 20, 13, $subject, ControlScope::Class_);
        $diagnostic = new ThresholdDiagnostic(14, $subject, 'complexity.ccn', 'invalid threshold', 31);
        $classLike = ClassLikeDeclaration::of($classDeclaration, ClassType::Class_, true, true)
            ->withLogicalClass(new LogicalClassPath(SymbolPath::forClass('Canonical', 'Thing')));

        $result = FileProcessingResult::success(
            filePath: $path,
            payload: new SuccessfulFileProcessing(
                fileBag: (new MetricBag())
                    ->with('size.loc', 7)
                    ->withEntry('codeSmell.eval', ['subjectKind' => 'file', 'line' => 7]),
                classLikeDeclarations: [$classLike],
                callableMetrics: [$callable],
                classMetrics: ['class' => ['subject' => $subject, 'metrics' => MetricBag::fromArray(['complexity.wmc' => 4]), 'line' => 11, 'start' => 24]],
                namespaceMetrics: [
                    'namespace:One' => [
                        'symbolPath' => SymbolPath::forNamespace('One'),
                        'metrics' => MetricBag::fromArray(['size.loc' => 3]),
                        'line' => 2,
                    ],
                ],
                dependencies: [$dependency, $interfaceParent, $documented, $dependency],
                suppressions: [$suppression],
                thresholdOverrides: [$override],
                thresholdDiagnostics: [$diagnostic],
            ),
            matchedVersion: new MatchedSourceVersion('opaque', false, true),
        );

        $restored = unserialize(serialize($result));

        self::assertInstanceOf(FileProcessingResult::class, $restored);
        self::assertTrue($restored->isSuccessful());
        self::assertEquals(new MatchedSourceVersion('opaque', false, true), $restored->matchedVersion);
        self::assertSame('src/X.php', $restored->filePath->value());
        self::assertSame(7, $restored->fileBag()->get('size.loc'));
        self::assertSame(['subjectKind' => 'file', 'line' => 7], $restored->fileBag()->entries('codeSmell.eval')[0]);
        self::assertEquals($callable, $restored->callableMetrics()[0]);
        self::assertSame(4, $restored->classMetrics()['class']['metrics']->get('complexity.wmc'));
        self::assertSame(3, $restored->namespaceMetrics()['namespace:One']['metrics']->get('size.loc'));
        self::assertEquals($result->dependencies(), $restored->dependencies());
        self::assertSame($restored->dependencies()[0], $restored->dependencies()[3]);
        self::assertSame($restored->filePath, $restored->dependencies()[0]->location->file());
        self::assertEquals($classLike, $restored->classLikeDeclarations()[0]);
        self::assertSame('One\\Thing', $restored->classLikeDeclarations()[0]->declaration->logical->toString());
        self::assertSame('Canonical\\Thing', $restored->classLikeDeclarations()[0]->logical->symbolPath->toString());
        // Pins Dependency::$describesNestedAnonymousClass surviving the
        // worker-IPC round trip specifically (not just via assertEquals'
        // reflection compare above) — a flag that defaults back to false on
        // unserialize would make the default parallel run silently disagree
        // with --workers=0 for every anonymous-class fixture in this plan.
        self::assertTrue($restored->dependencies()[0]->describesNestedAnonymousClass);
        self::assertTrue($restored->dependencies()[1]->interfaceExtends);
        $edge = $restored->dependencies()[2];
        self::assertEquals($documented, $edge);
        self::assertSame(DependencyType::Docblock, $edge->type);
        self::assertSame('declaration:class:One\Thing@src/X.php#1', $edge->source->toCanonical());
        self::assertSame('src/X.php:37', $edge->location->toString());
        $restoredSuppression = $restored->suppressions()[0];
        self::assertEquals($suppression, $restoredSuppression);
        self::assertSame(23, $restoredSuppression->position);
        self::assertNotNull($restoredSuppression->binding);
        self::assertSame('whole:40', $restoredSuppression->binding->reach->key());
        self::assertSame('class One\\Thing', $restoredSuppression->binding->reach->describe());
        self::assertEquals($override, $restored->thresholdOverrides()[0]);
        self::assertEquals($diagnostic, $restored->thresholdDiagnostics()[0]);
        self::assertSame(31, $restored->thresholdDiagnostics()[0]->position);
    }

    #[Test]
    public function itRoundTripsFileProcessingResultFailureViaPhpSerialize(): void
    {
        $result = FileProcessingResult::failure(
            filePath: RelativePath::fromString('src/Bad.php'),
            error: 'parse error',
            kind: FileProcessingFailureKind::Processing,
        );

        $restored = unserialize(serialize($result));

        self::assertInstanceOf(FileProcessingResult::class, $restored);
        self::assertFalse($restored->isSuccessful());
        self::assertSame('src/Bad.php', $restored->filePath->value());
        self::assertSame('parse error', $restored->error());
        self::assertSame(FileProcessingFailureKind::Processing, $restored->failureKind());
    }

}
