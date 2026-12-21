<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Run\Movement;

use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\ClassLikeDeclaration;
use Qualimetrix\Analysis\Evidence\DependencyModel\Contract\Dependency;
use Qualimetrix\Analysis\Run\Collection\DeclarationTraversal;
use Qualimetrix\Analysis\Run\Contract\Collection\SourceVersionInterface;
use Qualimetrix\Analysis\Run\Contract\Configuration\GeneratedFilePolicy;
use Qualimetrix\Analysis\Run\Contract\Configuration\RunConfiguration;
use Qualimetrix\Analysis\Run\Contract\Movement\BaseSourceInterface;
use Qualimetrix\Analysis\Run\Source\GeneratedHeader;
use Qualimetrix\Core\Path\RelativePath;
use SplFileInfo;
use Throwable;

/** Provisional raw facts from a single verified batch, including files with no declarations. */
final class PreviousSources
{
    /** @var array<string, RelativePath> */
    public private(set) array $paths = [];

    /** @var list<ClassLikeDeclaration> */
    public private(set) array $declarations = [];

    /** @var list<Dependency> */
    public private(set) array $dependencies = [];

    public function __construct(
        private readonly RunConfiguration $configuration,
        private readonly SourceFailures $failures,
    ) {}

    /** @param array<string, SourceVersionInterface> $versions */
    public function read(BaseSourceInterface $source, array $versions, DeclarationTraversal $traversal): void
    {
        $paths = array_keys($versions);
        $next = 0;
        try {
            $source->read($versions, function (string $path, string $bytes) use ($paths, &$next, $traversal): void {
                if (($paths[$next] ?? null) !== $path) {
                    $this->failures->record('unexpected-previous-source');

                    return;
                }
                ++$next;
                $this->accept($path, $bytes, $traversal);
            });
        } catch (Throwable) {
            $this->failures->record('previous-read-failed');

            return;
        }
        while (isset($paths[$next])) {
            $this->failures->record('missing-previous-source', $paths[$next++]);
        }
    }

    private function accept(string $path, string $bytes, DeclarationTraversal $traversal): void
    {
        $policy = $this->configuration->generatedFilePolicy;
        if ($policy === GeneratedFilePolicy::Exclude && !$policy->accepts(GeneratedHeader::matches($bytes))) {
            return;
        }
        $relative = RelativePath::fromString($path);
        $file = new SplFileInfo($this->configuration->projectRoot->joinRelative($relative)->value());
        try {
            $facts = $traversal->traverse($file, $bytes, $relative);
        } catch (Throwable) {
            $this->failures->record('previous-traversal-failed', $path);

            return;
        }
        $this->paths[$path] = $relative;
        foreach ($facts['declarations'] as $declaration) {
            if ($declaration->declaration->file->value() !== $path) {
                $this->failures->record('previous-attribution-mismatch', $path);

                return;
            }
            $this->declarations[] = $declaration;
        }
        foreach ($facts['dependencies'] as $dependency) {
            if ($dependency->source->file->value() !== $path) {
                $this->failures->record('previous-attribution-mismatch', $path);

                return;
            }
            $this->dependencies[] = $dependency;
        }
    }
}
