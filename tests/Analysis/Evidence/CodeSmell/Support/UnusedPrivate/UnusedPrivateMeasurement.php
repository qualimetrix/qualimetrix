<?php

declare(strict_types=1);

namespace Qualimetrix\Tests\Analysis\Evidence\CodeSmell\Support\UnusedPrivate;

use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateCollector;
use Qualimetrix\Analysis\Evidence\CodeSmell\UnusedPrivate\UnusedPrivateCompositionCollector;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\DependencyGraphInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ExternalClassSpellingInterface;
use Qualimetrix\Analysis\Evidence\DependencyModel\DependencyGraphBuilder;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\DeclarationRegistrarFactory;
use Qualimetrix\Analysis\Evidence\Measurement\Contract\MetricBag;
use Qualimetrix\Analysis\Evidence\Measurement\Repository\InMemoryMetricRepository;
use Qualimetrix\Core\Ast\NameResolution;
use Qualimetrix\Core\Path\RelativePath;

/** Runs the per-file collection and the run-wide judgement over in-memory sources. */
final class UnusedPrivateMeasurement
{
    /**
     * @param array<string, string> $files path => code
     *
     * @return MetricBag published metrics, each key suffixed with `:` and the class name
     */
    public static function byName(array $files, ?UnusedPrivateCollector $collector = null): MetricBag
    {
        $collector ??= new UnusedPrivateCollector();
        $composition = new UnusedPrivateCompositionCollector();
        $repository = new InMemoryMetricRepository([...$collector->getMetricDefinitions(), ...$composition->getMetricDefinitions()]);
        foreach ($files as $path => $code) {
            $collector->reset();
            self::traverse($code, $collector);
            $file = RelativePath::fromString($path);
            foreach ($collector->getClassesWithMetrics($file) as $class) {
                $repository->addSubject($class->subject, $class->metrics, $file, $class->line);
            }
        }
        $composition->calculate(self::noDependencies(), $repository);

        $result = new MetricBag();
        foreach ($repository->allClassDeclarations() as $info) {
            \assert($info->subject !== null);
            $published = $repository->getSubject($info->subject);
            $suffix = ':' . $info->symbolPath->toString();
            foreach ($composition->provides() as $key) {
                foreach ($published->entries($key) as $entry) {
                    $result = $result->withEntry($key . $suffix, $entry);
                }
                $value = $published->get($key);
                if ($value !== null) {
                    $result = $result->with($key . $suffix, $value);
                }
            }
        }

        return $result;
    }

    private static function noDependencies(): DependencyGraphInterface
    {
        return (new DependencyGraphBuilder(new class implements ExternalClassSpellingInterface {
            public function declaredSpelling(string $className): ?string
            {
                return null;
            }
        }))->build([], [])->graph;
    }

    public static function traverse(string $code, UnusedPrivateCollector $collector): void
    {
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        NameResolution::resolve($ast);
        $registrar = (new DeclarationRegistrarFactory())->createForFile();
        $collector->useDeclarationIndex($registrar->index());
        (new NodeTraverser($registrar, $collector->getVisitor()))->traverse($ast);
    }
}
