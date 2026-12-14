#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Regenerates the versioned snapshot of what a self-analysis run of `src/`
 * suppresses — `docs/internal/generated/suppression/composition.tsv`.
 *
 * The snapshot makes suppression-composition drift visible: `--check`
 * compares a fresh measurement with the versioned oracle. This is necessary
 * because changing a point threshold can alter suppressed counts without
 * affecting ordinary output, exit codes, or unrelated tests.
 * A self-analysis with any `neverMatched` suppressor refuses both generation
 * and checking with exit 3 before writing the composition snapshot. The
 * diagnostic lists every inert mechanism and suppressor. NarrowControl's
 * deliberately inert directives remain part of parallel-equivalence checking.
 *
 * **Run parameters are fixed here, not left to a caller.** The composition
 * is a function of them, and a forgotten flag would make the snapshot
 * unreadable as evidence:
 *   - target `src` from the repository root, so `bin/qmx` auto-discovers
 *     this repository's own `qmx.yaml` rather than a caller's working
 *     directory;
 *   - no `--baseline`: an evolving `qmx-baseline.json` must not change what
 *     this snapshot measures, and the `baseline` mechanism simply reports
 *     zero here as a result — that is the cost of measuring suppression
 *     independently of a mutable baseline, not a bug in this script;
 *   - `--format=suppressed`, which enables the same per-rule ledger capture
 *     as `--show-suppressed`, so both halves of the mechanism vocabulary are
 *     populated;
 *   - `--workers=4 --no-cache` for the bounded, cache-free measurement. The
 *     output is normalized and sorted below, so worker encounter order cannot
 *     change the snapshot.
 *
 * The parallel measurement is coupled to a standing equivalence control over
 * the compact `NarrowControl` directive corpus. Every invocation measures that
 * corpus once with `--workers=0` and once with the same bounded parallelism,
 * then compares the normalized composition, inert suppressors, and measured
 * exit code. That fixture is deliberately not `src/`: repeating the full
 * source-tree pass would erase the speed-up the parallel snapshot provides,
 * while the fixture has live and inert inline directives under an explicit
 * configuration and exercises the same suppressed formatter/projection path.
 *
 * **The key, and why only one mechanism needs its suppressor normalized.**
 * The key is mechanism x suppressor x channel x canonical subject x severity,
 * ordered by that key rather than by encounter order. Severity is part of the
 * key because a suppressed
 * finding's level (which decides `--fail-on` outcomes) could change while
 * every other field remains stable. The guard must distinguish two cases:
 *   (a) removing an `@qmx-ignore` directive, or an `@qmx-threshold`
 *       override that only tightens or loosens the level of an
 *       *already-suppressed* finding, must change some row's count (or
 *       remove/add a row). A `@qmx-threshold` override whose removal surfaces a
 *       finding no other mechanism holds back is outside this snapshot's
 *       domain by construction — see the note on scope below.
 *   (b) renaming a local (non-subject) symbol, or shifting line numbers by
 *       inserting blank lines, must change no row at all.
 *
 * **Scope: this is an oracle over the suppressed set, not the published
 * one.** A `@qmx-threshold` override can do two different things: narrow
 * the acceptance window of a finding some other mechanism already holds
 * back (probe (a) above catches that — the row's severity or count moves),
 * or gate whether a finding is suppressed *at all*. Removing an override of
 * the second kind turns a finding that was never in `suppressed` into one
 * that is published instead — this snapshot has nothing to diff, because it
 * never counted a row for a finding that was never suppressed. That case is
 * `composer selfcheck`'s domain (`bin/qmx check src/
 * --baseline=qmx-baseline.json --fail-on=warning`): the newly published
 * finding fails that gate directly, the same way any other new violation
 * would. The two oracles are complementary, not overlapping: this snapshot
 * answers "did a suppression decision change without our noticing", and
 * `composer selfcheck` answers "is everything actually published still
 * within the accepted thresholds".
 *
 * `suppressed`'s JSON does not publish `subject->toCanonical()` (the
 * declaration path with its rename-proof ordinal) — only `symbol`
 * (`symbolPath->toString()`, namespace/class/method names, no line or
 * ordinal) and `file`. That pair is this snapshot's stand-in for "canonical
 * subject": it carries no line number, so it survives probe (b), and
 * combined with `channel` it is precise enough for every case measured on
 * this repository's `src`. The gap it accepts: two non-first declarations of
 * the same name in one file (an ordinal collision) collapse into one row.
 * A directive removed from either declaration still changes that row's
 * count, so unilateral removal is caught. **Not caught:** moving a decision
 * between two such declarations — accepting ordinal 2 where ordinal 3 used
 * to be accepted, with the aggregate count held constant — is a genuine
 * blind spot, not mere granularity loss, because nothing in this key
 * changes. Closing it needs the wire format to publish the ordinal, which
 * is a `SuppressedFormatter` change outside this script.
 *
 * Per mechanism, the raw `suppressor` field is:
 *   - `suppression`      -> `file:line` of the `@qmx-ignore*` directive.
 *                            The only one of the seven that embeds a line
 *                            number, so the only one normalized here: the
 *                            trailing `:line` is stripped, leaving the file.
 *                            `file` + `symbol` already disambiguate distinct
 *                            declarations sharing that file, so nothing is
 *                            lost that those two fields do not already carry.
 *   - `path-suppression`,
 *     `namespace-suppression`,
 *     `rule-path-suppression`,
 *     `rule-namespace-suppression` -> a configured glob/namespace pattern or a
 *                            producer rule name. Neither ever contains a
 *                            line number; used unchanged.
 *   - `baseline`          -> `<subject->toCanonical()> <code>`, already
 *                            ordinal-based rather than line-based; unchanged.
 *   - `git-scope`         -> the configured git reference; unchanged.
 *
 * A sixth-mechanism drift would show up here as an unrecognized value from
 * `bin/qmx`'s own vocabulary (see {@see SuppressionMechanism} for the
 * dictionary-completeness guarantee); this script does not re-enumerate the
 * seven values itself.
 */

use Qualimetrix\Subprocess\ChildProcess;

require_once __DIR__ . '/subprocess/ChildProcess.php';

const SUPPRESSION_SNAPSHOT_WORKERS = 4;
const SUPPRESSION_SNAPSHOT_CONTROL_TARGET = 'tests/Analysis/Policy/Inline/Fixtures/NarrowControl';
const SUPPRESSION_SNAPSHOT_CONTROL_CONFIG = 'tests/Analysis/Policy/Inline/Fixtures/NarrowControl/qmx.yaml';

function generateSuppressionSnapshot(): int
{
    $arguments = array_slice($_SERVER['argv'] ?? [], 1);
    $check = in_array('--check', $arguments, true);

    $unknown = array_values(array_filter(
        $arguments,
        static fn(string $argument): bool => $argument !== '--check',
    ));

    if ($unknown !== []) {
        fwrite(STDERR, 'Unknown argument: ' . implode(', ', $unknown) . "\n");

        return 2;
    }

    $root = dirname(__DIR__);
    $compositionPath = $root . '/docs/internal/generated/suppression/composition.tsv';

    $controlFailure = verifyParallelSuppressionMeasurement($root);

    if ($controlFailure !== null) {
        fwrite(STDERR, $controlFailure);

        return 2;
    }

    $measurement = measureSuppressionComposition($root, 'src', SUPPRESSION_SNAPSHOT_WORKERS);

    if (is_string($measurement)) {
        fwrite(STDERR, $measurement);

        return 2;
    }

    [$compositionContent, $inertContent, $rowCount] = $measurement;

    return finishSuppressionSnapshot($compositionPath, $compositionContent, $inertContent, $rowCount, $check);
}

function finishSuppressionSnapshot(
    string $compositionPath,
    string $compositionContent,
    string $inertContent,
    int $rowCount,
    bool $check,
): int {
    $inertRefusal = describeInertSuppressors($inertContent);
    if ($inertRefusal !== null) {
        fwrite(STDERR, $inertRefusal);

        return 3;
    }

    if ($check) {
        return checkOne($compositionPath, $compositionContent)
            ? 1
            : reportUpToDate($compositionPath, $rowCount);
    }

    try {
        writeSuppressionSnapshotAtomically($compositionPath, $compositionContent);
    } catch (RuntimeException $error) {
        fwrite(STDERR, "Cannot write suppression snapshot: {$compositionPath}: {$error->getMessage()}\n");

        return 2;
    }
    fwrite(STDOUT, sprintf(
        "Wrote %s (%d rows).\n",
        $compositionPath,
        $rowCount,
    ));

    return 0;
}

/**
 * Composition TSV, inert TSV, row count, inert count, measured exit code — or an error message
 * on infrastructure failure (the process did not complete, output was not the
 * expected JSON), never a finding-level exit code, which `bin/qmx check`
 * uses even on a clean, fully measured run.
 *
 * @return array{0: string, 1: string, 2: int, 3: int, 4: int}|string
 */
function measureSuppressionComposition(
    string $root,
    string $target,
    int $workers,
    ?string $configuration = null,
): array|string {
    $qmxBin = $root . '/bin/qmx';
    $arguments = [
        \PHP_BINARY,
        $qmxBin,
        'check',
        $target,
        '--format=suppressed',
        '--workers=' . $workers,
        '--no-cache',
    ];

    if ($configuration !== null) {
        $arguments[] = '--config=' . $configuration;
    }

    // The command line, kept only for the messages below: run() takes the
    // argument list directly, so nothing here is shell-escaped or joined
    // into a string that a shell would re-parse.
    $cmd = implode(' ', array_map(escapeshellarg(...), $arguments));

    try {
        $result = ChildProcess::run($arguments, $root);
    } catch (\RuntimeException $error) {
        // Carried whole rather than restated: only run()'s own message
        // says which of its failures this was.
        return "`$cmd` did not complete: {$error->getMessage()}\n";
    }

    $stdout = $result['stdout'];
    $stderr = $result['stderr'];
    $exitCode = $result['exitCode'];

    // Only 0/1/2 carry a complete measurement. Refusal (3), incomplete
    // analysis (4), and internal error (5) cannot provide this snapshot.
    if ($exitCode > 2) {
        return sprintf(
            "`%s` exited %d, which is not a measured run (0-2). stderr:\n%s\n",
            $cmd,
            $exitCode,
            $stderr === '' ? '(none)' : $stderr,
        );
    }

    try {
        /** @var mixed $decoded */
        $decoded = json_decode($stdout, true, 512, \JSON_THROW_ON_ERROR);
    } catch (\JsonException $e) {
        return sprintf("`%s` did not print the expected JSON: %s\n", $cmd, $e->getMessage());
    }

    if (!is_array($decoded) || !isset($decoded['suppressed'], $decoded['neverMatched'])
        || !is_array($decoded['suppressed']) || !is_array($decoded['neverMatched'])
    ) {
        return sprintf("`%s` printed JSON without the expected `suppressed`/`neverMatched` keys.\n", $cmd);
    }

    /** @var list<array<string, mixed>> $suppressed */
    $suppressed = $decoded['suppressed'];
    /** @var list<array<string, mixed>> $neverMatched */
    $neverMatched = $decoded['neverMatched'];

    $counts = [];

    foreach ($suppressed as $entry) {
        $key = compositionKey($entry);
        $counts[$key] ??= 0;
        $counts[$key]++;
    }

    $inertKeys = [];

    foreach ($neverMatched as $entry) {
        $mechanism = (string) ($entry['mechanism'] ?? '');
        $suppressor = (string) ($entry['suppressor'] ?? '');
        $inertKeys[$mechanism . "\t" . $suppressor] = true;
    }

    ksort($counts, \SORT_STRING);
    ksort($inertKeys, \SORT_STRING);

    return [
        renderComposition($counts),
        renderInert(array_keys($inertKeys)),
        count($counts),
        count($inertKeys),
        $exitCode,
    ];
}

/**
 * The small control is intentionally run on every snapshot operation: it is
 * the evidence that enabling workers did not change this normalized oracle's
 * result, without paying for a second full `src/` self-analysis.
 */
function verifyParallelSuppressionMeasurement(string $root): ?string
{
    $sequential = measureSuppressionComposition(
        $root,
        SUPPRESSION_SNAPSHOT_CONTROL_TARGET,
        0,
        SUPPRESSION_SNAPSHOT_CONTROL_CONFIG,
    );

    if (is_string($sequential)) {
        return "Sequential suppression equivalence control failed:\n" . $sequential;
    }

    $parallel = measureSuppressionComposition(
        $root,
        SUPPRESSION_SNAPSHOT_CONTROL_TARGET,
        SUPPRESSION_SNAPSHOT_WORKERS,
        SUPPRESSION_SNAPSHOT_CONTROL_CONFIG,
    );

    if (is_string($parallel)) {
        return "Parallel suppression equivalence control failed:\n" . $parallel;
    }

    return describeSuppressionMeasurementDifference($sequential, $parallel);
}

/**
 * @param array{0: string, 1: string, 2: int, 3: int, 4: int} $sequential
 * @param array{0: string, 1: string, 2: int, 3: int, 4: int} $parallel
 */
function describeSuppressionMeasurementDifference(array $sequential, array $parallel): ?string
{
    if ($sequential === $parallel) {
        return null;
    }

    [$sequentialComposition, $sequentialInert, $sequentialRows, $sequentialInertCount, $sequentialExitCode] = $sequential;
    [$parallelComposition, $parallelInert, $parallelRows, $parallelInertCount, $parallelExitCode] = $parallel;

    $differences = [];
    if ($sequentialComposition !== $parallelComposition) {
        $differences[] = 'normalized composition differs';
    }
    if ($sequentialInert !== $parallelInert) {
        $differences[] = 'normalized inert suppressors differ';
    }
    if ($sequentialExitCode !== $parallelExitCode) {
        $differences[] = sprintf('exit code differs (%d sequential, %d parallel)', $sequentialExitCode, $parallelExitCode);
    }
    if ($sequentialRows !== $parallelRows || $sequentialInertCount !== $parallelInertCount) {
        $differences[] = sprintf(
            'normalized counts differ (%d/%d sequential, %d/%d parallel)',
            $sequentialRows,
            $sequentialInertCount,
            $parallelRows,
            $parallelInertCount,
        );
    }

    return 'Sequential and parallel suppression measurements disagree: ' . implode('; ', $differences) . ".\n";
}

/**
 * @param array<string, mixed> $entry One element of the `suppressed` list
 */
function compositionKey(array $entry): string
{
    $mechanism = (string) ($entry['mechanism'] ?? '');
    $suppressor = normalizeSuppressor($mechanism, (string) ($entry['suppressor'] ?? ''));
    $channel = (string) ($entry['channel'] ?? '');
    $file = $entry['file'] === null ? '(no file)' : (string) $entry['file'];
    $symbol = (string) ($entry['symbol'] ?? '');
    $severity = (string) ($entry['severity'] ?? '');

    return implode("\t", [$mechanism, $suppressor, $channel, $file, $symbol, $severity]);
}

/**
 * Strips the `:line` suffix `suppression`'s raw suppressor carries — see the
 * file docblock for why this is the only mechanism that needs it.
 */
function normalizeSuppressor(string $mechanism, string $suppressor): string
{
    if ($mechanism !== 'suppression') {
        return $suppressor;
    }

    $lastColon = strrpos($suppressor, ':');

    return $lastColon === false ? $suppressor : substr($suppressor, 0, $lastColon);
}

/**
 * @param array<string, int> $counts Key (see compositionKey()) => count, already sorted
 */
function renderComposition(array $counts): string
{
    $header = "mechanism\tsuppressor\tchannel\tfile\tsymbol\tseverity\tcount";
    $lines = [];

    foreach ($counts as $key => $count) {
        $lines[] = $key . "\t" . $count;
    }

    return $header . "\n" . ($lines === [] ? '' : implode("\n", $lines) . "\n");
}

/**
 * @param list<string> $keys Already-sorted `mechanism\tsuppressor` keys
 */
function renderInert(array $keys): string
{
    $header = "mechanism\tsuppressor";

    return $header . "\n" . ($keys === [] ? '' : implode("\n", $keys) . "\n");
}

function describeInertSuppressors(string $inertContent): ?string
{
    $lines = array_values(array_filter(
        explode("\n", trim($inertContent)),
        static fn(string $line): bool => $line !== '',
    ));
    array_shift($lines);

    if ($lines === []) {
        return null;
    }

    return "Self-analysis has inert suppressors (mechanism, suppressor):\n"
        . implode("\n", array_map(static fn(string $line): string => '  ' . $line, $lines))
        . "\nRemove each inert suppressor before regenerating the snapshot.\n";
}

function checkOne(string $path, string $fresh): bool
{
    $onDisk = is_file($path) ? file_get_contents($path) : false;

    if ($onDisk === false) {
        fwrite(STDERR, sprintf("%s does not exist. Run `composer suppression-snapshot` to generate it.\n", $path));

        return true;
    }

    if ($onDisk !== $fresh) {
        fwrite(STDERR, describeSuppressionSnapshotMismatch($onDisk, $fresh, $path));

        return true;
    }

    return false;
}

function reportUpToDate(string $compositionPath, int $rowCount): int
{
    fwrite(STDOUT, sprintf(
        "Checked %s (%d rows): up to date.\n",
        $compositionPath,
        $rowCount,
    ));

    return 0;
}

function describeSuppressionSnapshotMismatch(string $onDisk, string $fresh, string $path): string
{
    $onDiskLines = explode("\n", $onDisk);
    $freshLines = explode("\n", $fresh);
    $lineCount = max(count($onDiskLines), count($freshLines));

    $diffs = [];

    for ($line = 0; $line < $lineCount; $line++) {
        $committed = $onDiskLines[$line] ?? '<no such line on disk>';
        $regenerated = $freshLines[$line] ?? '<line removed by regeneration>';

        if ($committed !== $regenerated) {
            $diffs[] = sprintf(
                "  line %d:\n    committed:    %s\n    regenerated:  %s",
                $line + 1,
                $committed,
                $regenerated,
            );
        }
    }

    $shown = array_slice($diffs, 0, 10);
    $summary = sprintf(
        "%s is stale: %d of %d line(s) differ from a fresh measurement. Run `composer suppression-snapshot` to refresh it.\n",
        $path,
        count($diffs),
        $lineCount,
    );

    if (count($diffs) > count($shown)) {
        $summary .= sprintf("(showing first %d of %d diffs)\n", count($shown), count($diffs));
    }

    return $summary . implode("\n", $shown) . "\n";
}

/** PHP 8.6 dropped the arguments from a builtin's warning, so the call is named here. */
function failedFileOperation(string $call): string
{
    $message = error_get_last()['message'] ?? null;
    if ($message === null) {
        return $call . ': failed without an error.';
    }

    return $call . ': ' . (preg_replace('/^\w+\([^)]*\): /', '', $message) ?? $message);
}

function writeSuppressionSnapshotAtomically(string $path, string $contents): void
{
    $tmpPath = $path . '.tmp.' . getmypid();
    try {
        error_clear_last();
        if (@file_put_contents($tmpPath, $contents) === false) {
            throw new RuntimeException(failedFileOperation("file_put_contents({$tmpPath})"));
        }

        error_clear_last();
        if (!@rename($tmpPath, $path)) {
            throw new RuntimeException(failedFileOperation("rename({$tmpPath},{$path})"));
        }
    } finally {
        if (is_file($tmpPath) || is_link($tmpPath)) {
            unlink($tmpPath);
        } elseif (is_dir($tmpPath)) {
            rmdir($tmpPath);
        }
    }
}

// Include-safe: requiring this file from a test only defines the functions
// above (see e.g. normalizeSuppressor()), it does not run a self-analysis.
if (realpath((string) ($_SERVER['argv'][0] ?? '')) === realpath(__FILE__)) {
    exit(generateSuppressionSnapshot());
}
