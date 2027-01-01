<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Configuration\Contract\Document\ResolvedValueInterface;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRootsDecoder;

/** @phpstan-import-type ExceptionSite from StaleRootException */
final readonly class RootExceptionSites
{
    /** @param array<string, RequiredRoots> $project */
    public function __construct(private array $project = []) {}

    public static function fromSections(?ResolvedValueInterface $project, ?ResolvedValueInterface $effective): self
    {
        if ($project === null || $project === $effective) {
            return new self();
        }
        return new self(RequiredRootsDecoder::fromSection($project));
    }

    /**
     * @param callable(string): ?RequiredRoots $policyFor
     *
     * @return iterable<ExceptionSite>
     */
    public function displaced(callable $policyFor): iterable
    {
        foreach ($this->project as $name => $policy) {
            $effective = $policyFor($name);
            if ($effective?->roots === $policy->roots && $effective->exceptions === $policy->exceptions) {
                continue;
            }
            foreach ($this->sites($name, $policy) as $site) {
                $file = $site['file'];
                if (!isset($effective->exceptions[$file]) || $effective->deepestRoot($file) !== $site['root']) {
                    yield $site;
                }
            }
        }
    }

    /** @return iterable<ExceptionSite> */
    public function sites(string $view, RequiredRoots $policy, ?string $option = null): iterable
    {
        foreach ($policy->exceptions as $file => $reason) {
            $root = $policy->deepestRoot($file);
            \assert($root !== null);
            $source = $policy->exceptionSources[$file] ?? null;
            $option ??= (($source->path[1] ?? null) === 'views' ? 'architecture.views.' . $view : 'architecture') . '.required_root_exceptions';
            yield [
                'view' => $view,
                'root' => $root,
                'file' => $file,
                'option' => $option,
                'reason' => $reason,
                'source' => $source === null ? $option : RequiredRootSource::label($source) . ($source->line === null ? '' : ':' . $source->line),
            ];
        }
    }
}
