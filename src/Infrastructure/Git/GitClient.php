<?php

declare(strict_types=1);

namespace Qualimetrix\Infrastructure\Git;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Qualimetrix\Core\Path\AbsolutePath;
use Qualimetrix\Infrastructure\Git\ChangeListing\ChangedFile;
use Qualimetrix\Infrastructure\Git\ChangeListing\NameStatusListing;
use Qualimetrix\Infrastructure\Git\ChangeListing\NameStatusRecord;
use Qualimetrix\Infrastructure\Git\Comparison\ChangedPaths;
use Qualimetrix\Infrastructure\Git\Comparison\DiffEndpoints;
use Qualimetrix\Infrastructure\Git\Comparison\DiffObservation;
use Qualimetrix\Infrastructure\Git\Comparison\GitComparison;
use Qualimetrix\Infrastructure\Git\Comparison\SiteCandidates;
use Qualimetrix\Infrastructure\Git\Comparison\WorkingIndex;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;

/**
 * Client for executing git commands.
 *
 * Provides methods to get changed files from various git scopes.
 *
 * Paths in the constructor argument are the **project root**, not the git
 * top-level. When the project sits in a subdirectory of the git tree, raw
 * paths from `git diff --name-status` are git-toplevel-relative and must be
 * eagerly translated to project-relative form — this happens in
 * {@see NameStatusListing::changedFiles()} via {@see ChangedFile::fromGitOutput()}.
 */
final class GitClient
{
    private ?AbsolutePath $gitToplevelCache = null;

    public function __construct(
        private readonly AbsolutePath $projectRoot,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Returns the root directory of the git repository (the `git rev-parse
     * --show-toplevel`). May differ from the project root the client was
     * constructed with when the project sits in a strict subdirectory of
     * the git tree.
     */
    public function getRoot(): AbsolutePath
    {
        // The directory name itself may end in CR or LF.
        $root = $this->exec(['git', 'rev-parse', '--show-toplevel']);
        if (!str_ends_with($root, "\n") || !str_starts_with($root, '/')) {
            throw new RuntimeException('Git did not return an absolute checkout path terminated by LF.');
        }

        return AbsolutePath::fromString(substr($root, 0, -1));
    }

    /**
     * Gets files changed according to the given scope.
     *
     * @return list<ChangedFile>
     */
    public function getChangedFiles(string $scope): array
    {
        $endpoints = $this->validateScope($scope);

        return $this->withIndex($endpoints, fn(array $env): array => $this->parseNameStatus($this->listing($endpoints, $env)));
    }

    public function compare(string $scope, GitReportOptions $options = new GitReportOptions()): GitComparison
    {
        $endpoints = $this->validateScope($scope);
        return $this->withIndex($endpoints, fn(array $env): GitComparison => $this->capture($endpoints, $options, $env));
    }

    /**
     * @template T
     *
     * @param callable(array<string, string>): T $read
     *
     * @return T
     */
    private function withIndex(DiffEndpoints $endpoints, callable $read): mixed
    {
        if (!$endpoints->workingTree) {
            return $read([]);
        }
        $probe = $this->process(['git', 'rev-parse', '--git-path', 'index']);
        $probe->run();
        $path = $probe->getOutput();
        if (!$probe->isSuccessful() || !str_ends_with($path, "\n") || $path === "\n") {
            throw GitScopeRefusedException::indexUnavailable('Cannot locate index.');
        }
        $name = substr($path, 0, -1);
        $source = str_starts_with($name, '/') ? $name : $this->projectRoot->value() . '/' . $name;

        return (new WorkingIndex($source, $this->gitToplevel()->value(), $this->logger))
            ->during(static fn(string $index) => $read(['GIT_INDEX_FILE' => $index]));
    }

    /** @param array<string, string> $env */
    private function capture(DiffEndpoints $endpoints, GitReportOptions $options, array $env): GitComparison
    {
        $listing = $this->listing($endpoints, $env);
        $files = $this->parseNameStatus($listing);
        $root = $this->gitToplevel();
        if (!$options->movement && !$options->lines) {
            return new GitComparison($root, $endpoints, $files, null, [], $options);
        }

        $paths = ChangedPaths::listed($listing);
        $observation = new DiffObservation($root, $endpoints, $env);
        $pairs = $options->movement ? $observation->read() : null;
        if ($pairs !== null && !$paths->agreesWith($pairs)) {
            $pairs = null;
        }

        $sites = $options->lines
            ? SiteCandidates::read($paths->forLines($files, $root, $this->projectRoot), $observation, $pairs, $this->logger)
            : [];

        return new GitComparison($root, $endpoints, $files, $pairs, $sites, $options);
    }

    /**
     * Refuses, before any analysis runs, every scope git would refuse later.
     *
     * The set validated here has to equal the set that reaches git, or the
     * difference surfaces as a failed command rather than as a refusal. Two
     * shapes used to fall in that gap: `HEAD`, which returned early and then
     * failed in a repository with no commits, and a range of three or more
     * endpoints, whose parts each resolve while the range as a whole does not.
     *
     * `staged` permits an unborn branch: `git diff --cached`
     * compares against the empty tree when there is no HEAD, which is a
     * correct answer rather than a failure.
     */
    public function validateScope(string $scope): DiffEndpoints
    {
        $this->assertInsideWorkTree();

        return DiffEndpoints::resolve($scope, fn(string $ref): string => $this->commitId($ref, $scope));
    }

    private function commitId(string $reference, string $scope): string
    {
        if ($reference === '' || str_starts_with($reference, '-')) {
            throw new UnresolvedGitReferenceException($reference);
        }

        // Deliberately without `--quiet`. That flag suppresses the one line
        // saying why the revision was refused, and what it leaves behind does
        // not replace it: the exit code separates nothing, because a typo and
        // a damaged repository both reach this point as 128 with an empty
        // stderr. Measured over eighteen forms of refusal, every failure of
        // this command exits 128 and every one puts text on stderr, so there
        // is nothing here to classify and nothing to withhold — git's own
        // words are the answer, and they are relayed rather than read.
        // Relayed, so the environment is left alone and the text reaches the
        // user in the system's language; nothing reads it, so nothing breaks
        // when it is not English.
        $process = $this->process(
            ['git', 'rev-parse', '--verify', $reference . '^{commit}'],
        );
        $process->run();

        $id = trim($process->getOutput());
        if ($process->isSuccessful() && preg_match('/\A[0-9a-f]{40}(?:[0-9a-f]{24})?\z/', $id) === 1) {
            return $id;
        }
        if ($scope === 'staged' && !$process->isSuccessful() && $this->unbornBranch()) {
            // Pin the empty tree even if another process creates HEAD between reads.
            return trim($this->exec(['git', 'hash-object', '-t', 'tree', '--stdin']));
        }

        throw new UnresolvedGitReferenceException($reference, trim($process->getErrorOutput()));
    }

    private function unbornBranch(): bool
    {
        $symbolic = $this->process(['git', 'symbolic-ref', '--quiet', 'HEAD']);
        $symbolic->run();
        $branch = trim($symbolic->getOutput());
        if (!$symbolic->isSuccessful() || !str_starts_with($branch, 'refs/heads/')) {
            return false;
        }

        return $this->process(['git', 'show-ref', '--verify', '--quiet', $branch])->run() === 1;
    }

    /**
     * Asserts that the project root is inside a git repository.
     *
     * `git diff --cached` outside a repository fails with an unrelated "unknown
     * option" error, so relying on the downstream command's failure text cannot
     * name the real problem. This probe is the single source of truth for the
     * "not a git repository" case and yields a message the user can act on.
     */
    private function assertInsideWorkTree(): void
    {
        $process = $this->process(['git', 'rev-parse', '--is-inside-work-tree']);
        $process->run();

        if ($process->isSuccessful() && trim($process->getOutput()) === 'true') {
            return;
        }

        throw new NotAGitRepositoryException();
    }

    /**
     * @param array<string, string> $env
     *
     * @return list<NameStatusRecord>
     */
    private function listing(DiffEndpoints $endpoints, array $env): array
    {
        $output = $this->diff(['--name-status', '-z', ...$endpoints->arguments, '--'], $endpoints->scope, $env);

        return NameStatusRecord::parseStream($output);
    }

    /**
     * Returns (and lazily caches) the git top-level for the current repository.
     */
    private function gitToplevel(): AbsolutePath
    {
        return $this->gitToplevelCache ??= $this->getRoot();
    }

    /**
     * @param list<NameStatusRecord> $listing
     *
     * @return list<ChangedFile>
     */
    private function parseNameStatus(array $listing): array
    {
        return NameStatusListing::changedFiles($listing, $this->projectRoot, $this->gitToplevel(...), $this->logger);
    }

    /**
     * Executes a git command and returns its standard output.
     *
     * The command is an argument vector, so every element reaches git as one
     * literal argument. A ref or range is user input arriving from
     * `--report=git:...`, and git accepts refnames containing `;`, `|`, `&`,
     * `$(` and `>` — none of which this class has to quote.
     *
     * Reserved for commands that carry no user-supplied scope: a failure here
     * is the tool's problem, and stays an internal error. Everything driven by
     * `--report=git:...` goes through {@see diff()} instead.
     *
     * @param list<string> $command
     *
     * @throws RuntimeException if the command fails
     */
    private function exec(array $command): string
    {
        $process = $this->process($command);

        try {
            $process->mustRun();

            return $process->getOutput();
        } catch (ProcessFailedException $e) {
            throw new RuntimeException(
                \sprintf('Git command failed: %s', $e->getMessage()),
                0,
                $e,
            );
        }
    }

    /**
     * Runs one `git diff` for a user-supplied scope.
     *
     * The backstop under {@see validateScope()}: whatever that check missed,
     * the user still gets an input refusal quoting git rather than a Symfony
     * Process dump titled "Internal error". Validation is meant to leave
     * nothing for this branch to catch — a repository damaged between the two
     * commands is the only measured way in — so it is written as a condition
     * on the failure, not on which caller arrived.
     *
     * @param list<string> $arguments everything after `git diff`
     * @param array<string, string> $env
     *
     * @throws GitScopeRefusedException if git refuses the command
     */
    private function diff(array $arguments, string $scope, array $env): string
    {
        $process = $this->process(['git', 'diff', '--no-relative', ...$arguments]);

        try {
            $process->mustRun(null, $env);

            return $process->getOutput();
        } catch (ProcessFailedException) {
            $gitReport = trim($process->getErrorOutput());
            if (str_contains($gitReport, 'no-relative')) {
                throw GitScopeRefusedException::commandFailed($scope, 'Git 2.28 or newer is required for --no-relative. ' . $gitReport);
            }

            throw GitScopeRefusedException::commandFailed($scope, $gitReport);
        }
    }

    /** @param list<string> $command */
    private function process(array $command): Process
    {
        GitProcessAvailability::requireAvailable();

        return new Process($command, $this->projectRoot->value(), ['GIT_OPTIONAL_LOCKS' => '0']);
    }
}
