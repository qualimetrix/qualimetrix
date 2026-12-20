<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\Diff\DiffStream;
use Qualimetrix\Infrastructure\Git\Diff\Record\DiffRecord;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

/** Supplementary evidence. A failed read cannot invalidate the ordinary listing. */
final readonly class DiffObservation
{
    private const string LINE_FILTER = '--diff-filter=ACDMRT';

    private const array PATCH = [
        '-p', '--full-index', '-U0', '--inter-hunk-context=0', '--no-color',
        '--src-prefix=a/', '--dst-prefix=b/', '--submodule=short',
        '--output-indicator-new=+', '--output-indicator-old=-', '--output-indicator-context= ',
        '--diff-algorithm=myers', '--no-indent-heuristic',
    ];

    /** @param array<string, string> $environment */
    public function __construct(
        public AbsolutePath $root,
        public DiffEndpoints $endpoints,
        private array $environment = [],
    ) {}

    /**
     * @param list<string> $paths Literal names for line attribution.
     *
     * @return list<DiffRecord>|null
     */
    public function read(array $paths): ?array
    {
        return $this->capture([...self::PATCH, self::LINE_FILTER], $paths, new DiffStream(patch: true, collectLines: true, workingTree: $this->endpoints->workingTree));
    }

    /**
     * @param list<string> $paths
     *
     * @return list<DiffRecord>|null
     */
    public function metadata(array $paths): ?array
    {
        return $this->capture(self::PATCH, $paths, new DiffStream(patch: true, collectLines: false, workingTree: $this->endpoints->workingTree));
    }

    /** @return list<DiffRecord>|null */
    public function pairing(): ?array
    {
        return $this->capture([], [], new DiffStream(false, false));
    }

    /** @return list<DiffRecord>|null */
    public function linePairing(): ?array
    {
        return $this->capture([self::LINE_FILTER], [], new DiffStream(false, false));
    }

    /**
     * @param list<string> $options
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function command(array $options, array $paths): array
    {
        $diff = [
            '-c', 'core.quotePath=true',
            'diff', '--raw', '-z', '--no-abbrev', '-M', '--no-relative', '--no-ext-diff', '--no-textconv',
            ...$options,
            ...$this->endpoints->arguments, '--',
        ];
        if ($paths === []) {
            return ['git', ...$diff];
        }

        $command = ['git', ...$diff, ...self::pathspecs($paths)];
        $bytes = 0;
        foreach ($command as $argument) {
            $bytes += \strlen($argument) + 1 + \PHP_INT_SIZE;
            if ($bytes > 65536) {
                // ChangedPaths already bounded the original literal operands.
                return ['git', '--literal-pathspecs', ...$diff, ...$paths];
            }
        }

        return $command;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function pathspecs(array $paths): array
    {
        // Sorting with the separator puts any descendant immediately after its ancestor.
        $trees = array_map(static fn(string $path): string => $path . '/', $paths);
        sort($trees, \SORT_STRING);
        $specs = [];
        foreach ($trees as $i => $tree) {
            $specs[] = ':(top,literal)' . substr($tree, 0, -1);
            if (!str_starts_with($trees[$i + 1] ?? '', $tree)) {
                $specs[] = ':(top,exclude,literal)' . $tree;
            }
        }

        return $specs;
    }

    /**
     * @param list<string> $options
     * @param list<string> $paths
     *
     * @return list<DiffRecord>|null
     */
    private function capture(array $options, array $paths, DiffStream $stream): ?array
    {
        $process = new Process($this->command($options, $paths), $this->root->value(), [
            ...$this->environment,
            'LC_ALL' => 'C',
            'GIT_OPTIONAL_LOCKS' => '0',
            'GIT_DIFF_OPTS' => false,
            'GIT_LITERAL_PATHSPECS' => false,
            'GIT_GLOB_PATHSPECS' => false,
            'GIT_NOGLOB_PATHSPECS' => false,
            'GIT_ICASE_PATHSPECS' => false,
        ]);
        // A callback alone would still spool the entire patch inside Process.
        $process->disableOutput();
        try {
            $exit = $process->run(static function (string $type, string $chunk) use ($stream): void {
                if ($type === Process::OUT) {
                    $stream->push($chunk);
                }
            });
        } catch (RuntimeException) {
            return null;
        }

        return $exit === 0 ? $stream->finish() : null;
    }
}
