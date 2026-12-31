<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Finding\Contract\Filter;

use Closure;
use Qualimetrix\Analysis\Finding\Contract\Finding;
use Qualimetrix\Core\Pattern\NamespaceMatcher;

/**
 * Suppresses findings whose declared namespace matches configured exclusion patterns.
 *
 * Project-scoped channels are exempt through {@see ChannelFileScope}.
 * A class cycle summary or declaration diagnostic concerns the project, even when
 * it has an example location. Individual edges, including group cycle
 * findings, follow their source declaration's path and namespace exclusions.
 *
 * The finding transport can carry a file symbol with a declaration subject.
 * FindingNamespace retains that subject namespace when the symbol has none.
 * A file aggregate has no declaration namespace. When both symbol and subject
 * namespaces are null, no namespace pattern can suppress it; a declaration in
 * the global namespace carries the distinct value `''` and is compared.
 *
 * A finding on the project aggregate has no namespace to compare. Its symbol
 * path carries the display value `(project)` in that field, and comparing it
 * let `exact: '(project)'` — or a regex broad enough to match it — drop every
 * project-level finding, the unbound-suppression audit's report about that
 * very pattern included. Such a finding always passes; with nothing to bind
 * to, the pattern is then reported as matching no declared namespace.
 */
final readonly class NamespaceExclusionFilter implements FindingFilterInterface
{
    /** @param ?Closure(Finding, string): void $observe */
    public function __construct(
        private NamespaceMatcher $namespaceMatcher,
        private ChannelFileScope $fileScope,
        private ?Closure $observe = null,
    ) {}

    public function shouldInclude(Finding $finding): bool
    {
        if (!$this->fileScope->isFileScoped($finding->channel())) {
            return true;
        }

        $namespace = FindingNamespace::declared($finding);

        if ($namespace === null) {
            return true;
        }

        $match = $this->namespaceMatcher->matches($namespace);
        if ($match !== null && $this->observe !== null) {
            ($this->observe)($finding, $match->definition->display());
        }

        return $match === null;
    }
}
