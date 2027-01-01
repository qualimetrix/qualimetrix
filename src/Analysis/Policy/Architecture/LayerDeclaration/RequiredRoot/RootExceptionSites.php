<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\LayerDeclaration\RequiredRoot;

use Qualimetrix\Analysis\Policy\Architecture\View\PolicySource;
use Qualimetrix\Analysis\Policy\Architecture\View\RequiredRoots;

/** @phpstan-import-type ExceptionSite from StaleRootException */
final readonly class RootExceptionSites
{
    public function __construct(private RootObligations $obligations) {}

    /**
     * @param callable(string): ?RequiredRoots $policyFor
     *
     * @return iterable<ExceptionSite>
     */
    public function displaced(callable $policyFor): iterable
    {
        foreach ($this->obligations->displaced as $name => $policy) {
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
                'source' => $source === null ? $option : PolicySource::label($source) . ($source->line === null ? '' : ':' . $source->line),
            ];
        }
    }
}
