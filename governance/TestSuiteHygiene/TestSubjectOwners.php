<?php

declare(strict_types=1);

namespace Qualimetrix\Governance\TestSuiteHygiene;

use Composer\Autoload\ClassLoader;
use FilesystemIterator;
use LogicException;
use Qualimetrix\Analysis\Configuration\Contract\Pipeline\ConfigurationPipelineInterface;
use Qualimetrix\Analysis\Configuration\Contract\Pipeline\ConfigurationResolutionRequest;
use Qualimetrix\Analysis\Policy\Architecture\Configuration\ArchitectureConfigurationFactory;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerDefinition;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerLifecycle;
use Qualimetrix\Analysis\Policy\Architecture\Layer\LayerRegistry;
use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Core\Symbol\SymbolPath;
use Qualimetrix\Infrastructure\DependencyInjection\ContainerFactory;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Resolve only the production subjects named by coverage attributes. */
final class TestSubjectOwners
{
    /** @var array<string, string> layer ID => case-sensitive source directory below src/ */
    private array $paths = [];

    private readonly LayerRegistry $registry;
    private readonly ClassLoader $loader;

    public function __construct()
    {
        $this->loader = require TestTree::absolute('vendor/autoload.php');
        $pipeline = (new ContainerFactory())->create()->get(ConfigurationPipelineInterface::class);
        if (!$pipeline instanceof ConfigurationPipelineInterface) {
            throw new LogicException('Missing configuration pipeline');
        }

        $request = new ConfigurationResolutionRequest(AbsolutePath::fromString(TestTree::projectRoot()));
        $view = (new ArchitectureConfigurationFactory())->fromResolved($pipeline->resolve($request)->resolved())
            ->views->get('default');
        $this->registry = $view->registry();
        $owners = [];
        foreach ($view->entries() as $layer) {
            if (!$layer instanceof LayerDefinition || $layer->lifecycle !== LayerLifecycle::Active) {
                throw new LogicException('Test subjects require concrete active layers in default');
            }

            foreach ([$layer->membership, $layer->membership->exclude] as $criteria) {
                if ($criteria !== null && ($criteria->attributes !== [] || $criteria->memberAttributes !== []
                    || $criteria->extends !== [] || $criteria->implements !== [] || $criteria->namedTypes !== [])) {
                    throw new LogicException($layer->name . ' requires facts beyond the covered class name');
                }
            }

            if ($layer->name !== 'external') {
                $owners[$layer->name] = true;
            }
        }

        $root = TestTree::absolute('src');
        $directories = new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS);
        /** @var SplFileInfo $entry */
        foreach (new RecursiveIteratorIterator($directories, RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            if (!$entry->isDir() || $entry->isLink()) {
                continue;
            }

            $path = substr($entry->getPathname(), \strlen($root) + 1);
            $id = strtolower(str_replace('.', '-', self::ownerName($path)));
            if (!isset($owners[$id])) {
                continue;
            }
            if (isset($this->paths[$id])) {
                throw new LogicException("Ambiguous owner {$id}: {$path} and {$this->paths[$id]}");
            }
            $this->paths[$id] = $path;
        }

        $missing = array_diff_key($owners, $this->paths);
        if ($missing !== []) {
            throw new LogicException('No source directory for ' . implode(', ', array_keys($missing)));
        }
    }

    private static function ownerName(string $path): string
    {
        return $path === 'Core' ? 'Core.Neutral' : str_replace('/', '.', $path);
    }

    /** @return array<string, string> owner path => display name */
    public function ownerPaths(): array
    {
        $owners = [];
        foreach ($this->paths as $path) {
            $owners[$path] = self::ownerName($path);
        }
        ksort($owners);

        return $owners;
    }

    public function ownerOf(string $class): ?string
    {
        if (!$this->declared($class)) {
            return null;
        }

        $layer = $this->registry->resolveLayer(SymbolPath::fromClassFqn($class));

        return $this->paths[$layer] ?? throw new LogicException("No default owner for {$class}");
    }

    private function declared(string $class): bool
    {
        if (!str_starts_with($class, 'Qualimetrix\\')) {
            return false;
        }

        $relative = 'src/' . str_replace('\\', '/', substr($class, \strlen('Qualimetrix\\')));
        $directory = TestTree::absolute(\dirname($relative));
        if (realpath($directory) !== $directory) {
            return false;
        }

        $file = $this->loader->findFile($class);
        if ($file !== false) {
            $candidate = realpath($file);
            if ($candidate === false || \dirname($candidate) !== $directory) {
                return false;
            }

            return \in_array($class, TestTree::declarationsIn(TestTree::relativePath($candidate))['classes'], true);
        }

        // PSR-4 misses secondary declarations such as DerivedCollectorExecutionPlan.
        /** @var SplFileInfo $entry */
        foreach (new FilesystemIterator($directory) as $entry) {
            if ($entry->getExtension() === 'php' && $entry->isFile() && !$entry->isLink()
                && \in_array($class, TestTree::declarationsIn(TestTree::relativePath($entry->getPathname()))['classes'], true)) {
                return true;
            }
        }

        return false;
    }
}
