<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git\Comparison;

use Closure;
use Psr\Log\LoggerInterface;
use Qualimetrix\Core\FileTarget\NativeCall;
use Qualimetrix\Infrastructure\Git\GitScopeRefusedException;
use Throwable;

/** Git diff may refresh stat-only differences even with GIT_OPTIONAL_LOCKS=0. */
final readonly class WorkingIndex
{
    public function __construct(private string $source, private string $root, private LoggerInterface $logger) {}

    /**
     * @template T
     *
     * @param Closure(string): T $read
     *
     * @return T
     */
    public function during(Closure $read): mixed
    {
        $directory = $this->scratch();
        $index = $directory . '/index';
        try {
            // A failed lock attempt stops refresh_index_quietly after Git filters stat-only changes.
            self::reserve($index . '.lock');
            $this->copy($index);

            return $read($index);
        } catch (GitScopeRefusedException $failure) {
            throw $failure->withIndexPath($index, $this->source);
        } finally {
            self::remove($index);
            self::remove($index . '.lock');
            [$clean] = NativeCall::attempt(static fn() => rmdir($directory));
            if (!$clean) {
                $this->warnCleanup($directory);
            }
        }
    }

    private function warnCleanup(string $directory): void
    {
        try {
            $this->logger->warning('Private Git index cleanup failed; inspect {directory}.', ['directory' => $directory]);
        } catch (Throwable) {
            // A failed diagnostic must preserve the original listing or refusal.
            return;
        }
    }

    private function scratch(): string
    {
        $temp = realpath(sys_get_temp_dir());
        $parent = realpath(\dirname($this->source));
        if ($temp === false || $parent === false || !is_executable($parent)
            || str_starts_with($temp . '/', rtrim($this->root, '/') . '/')
            || str_starts_with($temp . '/', rtrim($parent, '/') . '/')
        ) {
            throw GitScopeRefusedException::indexUnavailable('No separate temporary directory or inaccessible index parent.');
        }
        $directory = $temp . '/qmx-index-' . bin2hex(random_bytes(16));
        [$created] = NativeCall::attempt(static fn() => mkdir($directory, 0700));
        if (!$created) {
            throw GitScopeRefusedException::indexUnavailable('Cannot create private directory.');
        }

        return $directory;
    }

    private static function reserve(string $name): void
    {
        [$lock] = NativeCall::attempt(static fn() => fopen($name, 'xbe'));
        if ($lock === false || !fclose($lock)) {
            throw GitScopeRefusedException::indexUnavailable('Cannot reserve private lock.');
        }
    }

    private static function remove(string $name): void
    {
        NativeCall::attempt(static fn() => unlink($name));
    }

    private function copy(string $index): void
    {
        clearstatcache(true, $this->source);
        [$stat] = NativeCall::attempt(fn() => stat($this->source));
        if ($stat === false) {
            $this->requireAbsent();

            return;
        }
        if (($stat['mode'] & 0170000) !== 0100000) {
            throw GitScopeRefusedException::indexUnavailable('Expected a regular index file.');
        }
        [$input] = NativeCall::attempt(fn() => fopen($this->source, 'rbe'));
        if ($input === false) {
            throw GitScopeRefusedException::indexUnavailable('Cannot read index.');
        }
        try {
            $opened = fstat($input);
            if ($opened === false || $stat['dev'] !== $opened['dev'] || $stat['ino'] !== $opened['ino']) {
                throw GitScopeRefusedException::indexUnavailable('Index changed while opening.');
            }
            self::transfer($input, $index, $opened['size']);
            // Round down: Git must recheck entries written in the same second as the index.
            [$dated] = NativeCall::attempt(static fn() => touch($index, $opened['mtime']));
            if (!$dated) {
                throw GitScopeRefusedException::indexUnavailable('Cannot preserve index timestamp.');
            }
        } finally {
            fclose($input);
        }
    }

    private function requireAbsent(): void
    {
        [$names] = NativeCall::attempt(fn() => scandir(\dirname($this->source), \SCANDIR_SORT_NONE));
        if ($names === false || \in_array(basename($this->source), $names, true)) {
            throw GitScopeRefusedException::indexUnavailable('Cannot establish index absence.');
        }
    }

    /** @param resource $input */
    private static function transfer(mixed $input, string $index, int $size): void
    {
        [$output] = NativeCall::attempt(static fn() => fopen($index, 'xbe'));
        if ($output === false) {
            throw GitScopeRefusedException::indexUnavailable('Cannot create private index.');
        }
        try {
            [$written] = NativeCall::attempt(static fn() => stream_copy_to_stream($input, $output));
            [$flushed] = NativeCall::attempt(static fn() => fflush($output));
        } finally {
            [$closed] = NativeCall::attempt(static fn() => fclose($output));
        }
        if ($written !== $size || !$flushed || !$closed) {
            throw GitScopeRefusedException::indexUnavailable('Incomplete private index copy.');
        }
    }
}
