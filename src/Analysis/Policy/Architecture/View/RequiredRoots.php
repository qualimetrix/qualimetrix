<?php

declare(strict_types=1);

namespace Qualimetrix\Analysis\Policy\Architecture\View;

use Qualimetrix\Analysis\Configuration\Contract\Document\Provenance;

/** Project-relative directories and exact PHP exceptions in one view. */
final readonly class RequiredRoots
{
    /** @var array<string, non-empty-list<string>> */
    public array $roots;
    /** @var array<string, string> */
    public array $exceptions;

    /**
     * @param array<string, non-empty-list<string>> $roots
     * @param array<string, string> $exceptions
     * @param array<string, Provenance> $rootSources
     * @param array<string, Provenance> $exceptionSources
     */
    public function __construct(
        array $roots = [],
        array $exceptions = [],
        public array $rootSources = [],
        public array $exceptionSources = [],
    ) {
        foreach ($roots as $path => $layers) {
            sort($layers, \SORT_STRING);
            $roots[$path] = $layers;
        }
        ksort($roots, \SORT_STRING);
        ksort($exceptions, \SORT_STRING);
        $this->roots = $roots;
        $this->exceptions = $exceptions;
    }

    /** The file itself cannot be its containing directory. */
    public function deepestRoot(string $file): ?string
    {
        while (($slash = strrpos($file, '/')) !== false) {
            $file = substr($file, 0, $slash);
            if (isset($this->roots[$file])) {
                return $file;
            }
        }

        return isset($this->roots['.']) ? '.' : null;
    }
}
