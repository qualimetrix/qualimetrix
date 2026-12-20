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
    private const array PATCH = [
        '-p', '--full-index', '-U0', '--inter-hunk-context=0', '--no-color',
        '--src-prefix=a/', '--dst-prefix=b/', '--submodule=short',
        '--output-indicator-new=+', '--output-indicator-old=-', '--output-indicator-context= ',
        '--diff-algorithm=myers', '--no-indent-heuristic',
    ];

    public function __construct(
        private AbsolutePath $root,
        public DiffEndpoints $endpoints,
    ) {}

    /**
     * @param list<string>|null $paths Literal names for line attribution. Null requests movement only.
     *
     * @return list<DiffRecord>|null
     */
    public function read(?array $paths = null): ?array
    {
        $lines = $paths !== null;
        $patch = $lines || $this->endpoints->workingTree;

        return $this->capture($patch ? self::PATCH : [], $paths);
    }

    /** @return list<DiffRecord>|null */
    public function pairing(): ?array
    {
        return $this->capture([], null);
    }

    /**
     * @param list<string> $options
     * @param list<string>|null $paths
     *
     * @return list<DiffRecord>|null
     */
    private function capture(array $options, ?array $paths): ?array
    {
        $process = new Process([
            'git', '--literal-pathspecs', '-c', 'core.quotePath=true',
            'diff', '--raw', '-z', '--no-abbrev', '-M', '--no-relative', '--no-ext-diff', '--no-textconv',
            ...$options,
            ...$this->endpoints->arguments, '--', ...($paths ?? []),
        ], $this->root->value(), [
            'LC_ALL' => 'C',
            'GIT_OPTIONAL_LOCKS' => '0',
            'GIT_DIFF_OPTS' => false,
            'GIT_GLOB_PATHSPECS' => false,
            'GIT_NOGLOB_PATHSPECS' => false,
            'GIT_ICASE_PATHSPECS' => false,
        ]);
        $stream = new DiffStream($options !== [], $paths !== null);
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
