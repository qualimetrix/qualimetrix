#!/usr/bin/env python3
"""Run the configured PHPUnit aggregate as isolated, verified suite shards.

The runner deliberately proves that every configured suite in SUITES partitions
the same test IDs as the aggregate before it starts a shard. That prevents a
fast, green parallel run from silently omitting a directory or executing a test
twice. A suite declared in phpunit.xml.dist and missing from SUITES therefore
refuses the run rather than disappearing from it.

Usage:
    python3 scripts/phpunit-aggregate.py [--jobs=1..N] [--timeout=SECONDS]
    (N is len(SUITES); the default runs every shard concurrently.)

    python3 scripts/phpunit-aggregate.py --print-commands --cache-root=DIR
    prints, as JSON, the exact argv each suite shard would be started with.
    It runs nothing. A reader that has to know what `composer check` executes
    gets it from here rather than from a second reading of this file, and
    shard_command() is the single place both the print and the run come from.

    QMX_PHPUNIT_PROFILE=1 adds per-suite JUnit files in the runner's temporary
    cache and prints discovery time, shard wall times, and the 30 slowest cases.
    The temporary files are removed after publication. The same environment
    variable makes --print-commands show the profiled command.

The command names the configuration explicitly and retains the aggregate's
no-coverage, benchmark and gate exclusions. Suite output is captured per shard, then published only after the
run in the fixed PHPUnit-suite order.
"""

from __future__ import annotations

import argparse
import errno
import json
import math
import os
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import xml.etree.ElementTree as ET
from dataclasses import dataclass
from pathlib import Path
from typing import Sequence


ROOT = Path(__file__).resolve().parent.parent
SUITES = ("Unit", "Integration", "Functional", "Infrastructure", "Tooling", "Governance")
# Both listings use the same XML. Require the independent comparisons with
# the filesystem and with the unfiltered listing even when a filter drops
# part of the hygiene suite.
DISCOVERY_GUARDS = (
    r"Qualimetrix\Governance\TestSuiteHygiene\TestFilesAreExecutedTest::itExecutesEveryTestClassTheTreeDeclares",
    r"Qualimetrix\Governance\TestSuiteHygiene\TestFilesAreExecutedTest::itNamesEveryCaseTheRunnerExcludesFromCheck",
)
# Named rather than left to PHPUnit's search, which takes a local phpunit.xml
# ahead of phpunit.xml.dist: that file is git-ignored, so a developer's tree
# would run a different configuration than CI while both reported success.
CONFIGURATION = ROOT / "phpunit.xml.dist"
DECLARED_RESIDUE = ROOT / "tests/TestSupport/WorkingDirectory/declared-residue.tsv"
COMMON_ARGUMENTS = (
    f"--configuration={CONFIGURATION}",
    "--no-coverage",
    "--exclude-group=benchmark",
    "--exclude-group=finding-gate-e2e",
)
REFUSAL_EXIT = 2
TIMEOUT_EXIT = 124


class RunnerRefusal(RuntimeError):
    """The runner cannot prove that parallel execution preserves aggregate coverage."""


class RunnerCancelled(RuntimeError):
    """An external signal requested cleanup of every active child group."""

    def __init__(self, signum: int):
        self.signum = signum
        super().__init__(f"received {signal.Signals(signum).name}")


def raise_if_cancelled(requested: list[int]) -> None:
    if requested:
        raise RunnerCancelled(requested[0])


@dataclass
class Shard:
    suite: str
    stdout_path: Path
    stderr_path: Path
    process: subprocess.Popen[bytes] | None = None
    stdout_handle: object | None = None
    stderr_handle: object | None = None
    process_group: int | None = None
    exit_code: int | None = None
    started_at: float | None = None
    elapsed: float | None = None
    working_directory: Path | None = None
    residue_report: Path | None = None


def declared_residue(path: Path = DECLARED_RESIDUE) -> set[str]:
    try:
        with path.open(encoding="utf-8", newline="") as handle:
            reader = (line.rstrip("\r\n").split("\t") for line in handle)
            if next(reader, None) != ["entry", "reason"]:
                raise RunnerRefusal("invalid declared suite residue header")
            entries: set[str] = set()
            for row in reader:
                if (
                    len(row) != 2 or not row[1].strip() or not row[0]
                    or "/" in row[0] or "\\" in row[0] or row[0] in (".", "..")
                    or row[0] in entries
                ):
                    raise RunnerRefusal(f"invalid declared suite residue: {row!r}")
                entries.add(row[0])
            return entries
    except OSError as error:
        raise RunnerRefusal(f"cannot read declared suite residue: {error}") from error


def judge_shard_working_directory(shard: Shard) -> None:
    if shard.working_directory is None:
        return
    entries = sorted(path.name for path in shard.working_directory.iterdir())
    if entries:
        shard.exit_code = REFUSAL_EXIT
        with shard.stderr_path.open("a", encoding="utf-8") as handle:
            handle.write("shard cwd not empty: " + ", ".join(entries) + "\n")


def judge_declared_residue(shards: Sequence[Shard], declared: set[str]) -> None:
    if not all(shard.exit_code == 0 for shard in shards):
        return
    observed: set[str] = set()
    for shard in shards:
        if shard.residue_report is None:
            raise RunnerRefusal(f"{shard.suite}: no suite residue report")
        try:
            entries = set(shard.residue_report.read_text(encoding="utf-8").splitlines())
        except OSError as error:
            raise RunnerRefusal(f"{shard.suite}: cannot read suite residue report: {error}") from error
        if entries - declared:
            raise RunnerRefusal(f"{shard.suite}: undeclared suite residue report: {sorted(entries - declared)}")
        observed |= entries
        print(f"[phpunit-aggregate] {shard.suite} declared residue: {', '.join(sorted(entries)) or '(none)'}")
    stale = declared - observed
    if stale:
        raise RunnerRefusal(
            "stale declared residue " + ", ".join(sorted(stale))
            + ": nothing leaves it any more — delete the row"
        )


def parse_positive_int(value: str) -> int:
    try:
        parsed = int(value)
    except ValueError as error:
        raise argparse.ArgumentTypeError("must be an integer") from error
    if not 1 <= parsed <= len(SUITES):
        raise argparse.ArgumentTypeError(f"must be between 1 and {len(SUITES)}")
    return parsed


def parse_positive_seconds(value: str) -> float:
    try:
        parsed = float(value)
    except ValueError as error:
        raise argparse.ArgumentTypeError("must be a number of seconds") from error
    if parsed <= 0:
        raise argparse.ArgumentTypeError("must be greater than zero")
    return parsed


def parse_arguments(arguments: Sequence[str]) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--phpunit",
        type=Path,
        default=ROOT / "vendor/bin/phpunit",
        help="PHPUnit executable (default: %(default)s)",
    )
    parser.add_argument("--jobs", type=parse_positive_int, default=len(SUITES), help="Concurrent suite shards")
    parser.add_argument(
        "--print-commands",
        action="store_true",
        help="Print the per-suite commands as JSON and exit without running anything",
    )
    parser.add_argument(
        "--cache-root",
        type=Path,
        default=None,
        help="Cache root the printed commands point at (required with --print-commands)",
    )
    parser.add_argument(
        "--timeout",
        type=parse_positive_seconds,
        default=900.0,
        help="Deadline for discovery and all suite shards in seconds",
    )
    parser.add_argument(
        "--heartbeat",
        type=parse_positive_seconds,
        default=30.0,
        help="Progress heartbeat interval in seconds",
    )
    return parser.parse_args(arguments)


def list_command(phpunit: Path, suite: str | None) -> list[str]:
    command = [str(phpunit), "--list-tests", *COMMON_ARGUMENTS]
    if suite is not None:
        command.append(f"--testsuite={suite}")
    return command


def shard_command(phpunit: Path, suite: str, cache_directory: Path, profile: bool = False) -> list[str]:
    """The exact argv one suite shard is started with.

    Both the run and `--print-commands` come through here, so what a reader is
    told `composer check` executes cannot drift from what it executes.
    """
    command = [
        str(phpunit),
        *COMMON_ARGUMENTS,
        f"--cache-directory={cache_directory}",
        f"--testsuite={suite}",
    ]
    if profile:
        command.append(f"--log-junit={cache_directory / 'junit.xml'}")
    return command


def printable_commands(phpunit: Path, cache_root: Path, profile: bool = False) -> dict[str, list[str]]:
    if profile:
        return {suite: shard_command(phpunit, suite, cache_root / suite, True) for suite in SUITES}
    return {suite: shard_command(phpunit, suite, cache_root / suite) for suite in SUITES}


def run_listing(phpunit: Path, suite: str | None, timeout: float, requested: list[int]) -> list[str]:
    label = "aggregate" if suite is None else f"suite {suite}"
    try:
        process = subprocess.Popen(
            list_command(phpunit, suite),
            cwd=ROOT,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            start_new_session=True,
        )
    except OSError as error:
        raise RunnerRefusal(f"cannot list tests for {label}: {error}") from error

    deadline = time.monotonic() + timeout
    try:
        while True:
            raise_if_cancelled(requested)
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                raise RunnerRefusal(f"cannot list tests for {label}: timed out")
            try:
                stdout_bytes, stderr_bytes = process.communicate(timeout=min(0.05, remaining))
            except subprocess.TimeoutExpired:
                continue
            raise_if_cancelled(requested)
            break
    except BaseException as cause:
        try:
            terminate_process_group(process, process.pid)
        except RunnerRefusal as error:
            raise RunnerRefusal(f"{cause}; listing cleanup: {error}") from error
        raise

    if process.returncode != 0:
        raise RunnerRefusal(f"cannot list tests for {label}: PHPUnit exited {process.returncode}")
    if stderr_bytes:
        raise RunnerRefusal(f"cannot list tests for {label}: PHPUnit wrote to stderr")

    try:
        stdout = stdout_bytes.decode("utf-8", errors="strict")
    except UnicodeDecodeError as error:
        raise RunnerRefusal(f"cannot list tests for {label}: stdout is not UTF-8") from error
    return parse_test_ids(stdout, label)


def parse_test_ids(output: str, label: str) -> list[str]:
    """Parse PHPUnit 12's documented human-readable list without guessing around noise."""
    lines = output.splitlines()
    headers = [index for index, line in enumerate(lines) if line == "Available tests:"]
    if len(headers) != 1:
        raise RunnerRefusal(f"cannot parse test list for {label}: expected one Available tests header")

    identifiers: list[str] = []
    for line in lines[headers[0] + 1 :]:
        if not line.startswith(" - "):
            raise RunnerRefusal(f"cannot parse test list for {label}: unexpected line after header")
        identifier = line[3:]
        if not identifier:
            raise RunnerRefusal(f"cannot parse test list for {label}: empty test identifier")
        identifiers.append(identifier)

    if not identifiers:
        raise RunnerRefusal(f"cannot parse test list for {label}: no test identifiers")
    duplicates = duplicate_ids(identifiers)
    if duplicates:
        raise RunnerRefusal(
            f"cannot parse test list for {label}: duplicate test identifiers: {', '.join(duplicates)}"
        )
    return identifiers


def duplicate_ids(identifiers: Sequence[str]) -> list[str]:
    seen: set[str] = set()
    duplicates: set[str] = set()
    for identifier in identifiers:
        if identifier in seen:
            duplicates.add(identifier)
        seen.add(identifier)
    return sorted(duplicates)


def assert_partition(expected: Sequence[str], suite_ids: dict[str, Sequence[str]]) -> None:
    expected_duplicates = duplicate_ids(expected)
    if expected_duplicates:
        raise RunnerRefusal(f"aggregate list has duplicate test identifiers: {', '.join(expected_duplicates)}")

    owner_by_id: dict[str, str] = {}
    overlaps: list[str] = []
    for suite in SUITES:
        for identifier in suite_ids[suite]:
            previous_owner = owner_by_id.setdefault(identifier, suite)
            if previous_owner != suite:
                overlaps.append(f"{identifier} ({previous_owner}, {suite})")

    expected_set = set(expected)
    actual_set = set(owner_by_id)
    missing = sorted(expected_set - actual_set)
    unexpected = sorted(actual_set - expected_set)
    if overlaps or missing or unexpected:
        details: list[str] = []
        if overlaps:
            details.append("overlaps=" + "; ".join(sorted(overlaps)))
        if missing:
            details.append("missing=" + ", ".join(missing))
        if unexpected:
            details.append("unexpected=" + ", ".join(unexpected))
        raise RunnerRefusal("PHPUnit suite partition mismatch: " + " | ".join(details))
    for guard in DISCOVERY_GUARDS:
        if guard not in suite_ids["Governance"]:
            raise RunnerRefusal(f"Governance is missing the discovery guard: {guard}")


def discover_partition(phpunit: Path, deadline: float, requested: list[int]) -> None:
    raise_if_cancelled(requested)
    expected = run_listing(phpunit, None, remaining_seconds(deadline), requested)
    suites = {
        suite: run_listing(phpunit, suite, remaining_seconds(deadline), requested)
        for suite in SUITES
    }
    assert_partition(expected, suites)


def remaining_seconds(deadline: float) -> float:
    remaining = deadline - time.monotonic()
    if remaining <= 0:
        raise RunnerRefusal("deadline expired before PHPUnit discovery completed")
    return remaining


def start_shard(phpunit: Path, shard: Shard, cache_root: Path, profile: bool = False) -> None:
    cache_directory = cache_root / shard.suite
    cache_directory.mkdir()
    shard.working_directory = cache_root / (shard.suite + ".cwd")
    shard.working_directory.mkdir()
    shard.residue_report = cache_root / (shard.suite + ".residue")
    environment = os.environ.copy()
    environment["QMX_SUITE_RESIDUE_REPORT"] = str(shard.residue_report)
    command = (
        shard_command(phpunit, shard.suite, cache_directory, True)
        if profile else shard_command(phpunit, shard.suite, cache_directory)
    )
    shard.stdout_handle = shard.stdout_path.open("wb")
    shard.stderr_handle = shard.stderr_path.open("wb")
    try:
        shard.process = subprocess.Popen(
            command,
            cwd=shard.working_directory,
            env=environment,
            stdout=shard.stdout_handle,
            stderr=shard.stderr_handle,
            start_new_session=True,
        )
        shard.started_at = time.monotonic()
        shard.process_group = shard.process.pid
    except OSError:
        close_shard_handles(shard)
        raise


def close_shard_handles(shard: Shard) -> None:
    for handle_name in ("stdout_handle", "stderr_handle"):
        handle = getattr(shard, handle_name)
        if handle is not None:
            handle.close()
            setattr(shard, handle_name, None)


def terminate_process_group(process: subprocess.Popen[bytes], process_group: int) -> None:
    refusal = None
    # A worker may ignore TERM even when the leader exited.
    for operation in (signal.SIGTERM, signal.SIGKILL):
        gone = False
        try:
            os.killpg(process_group, operation)
        except ProcessLookupError:
            gone = True
        except OSError as error:
            if error.errno != errno.EPERM:
                raise RunnerRefusal(f"cannot signal process group {process_group} ({operation.name}): {error}") from error
            refusal = error
            break
        try:
            process.wait(timeout=2)
        except subprocess.TimeoutExpired as error:
            if gone or operation == signal.SIGKILL:
                raise RunnerRefusal(f"process group {process_group} leader survived {operation.name}") from error
        if gone:
            return

    # Darwin reports EPERM for a zombie-only group until its last member
    # is reaped. Only ESRCH proves disappearance; never resend a signal here.
    deadline = time.monotonic() + 1.0
    while True:
        process.poll()
        try:
            os.killpg(process_group, 0)
        except ProcessLookupError:
            process.poll()
            return
        except OSError as error:
            if error.errno != errno.EPERM:
                raise RunnerRefusal(f"cannot inspect process group {process_group}: {error}") from error
            if refusal is None:
                refusal = error
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            message = f"process group {process_group} still present after {operation.name}"
            if refusal is not None:
                raise RunnerRefusal(f"{message}: {refusal}") from refusal
            raise RunnerRefusal(message)
        time.sleep(min(0.01, remaining))


def terminate_shard(shard: Shard) -> None:
    if shard.process is None or shard.process_group is None:
        return
    terminate_process_group(shard.process, shard.process_group)


def terminate_shards(shards: Sequence[Shard]) -> None:
    first_error: RunnerRefusal | None = None
    for shard in shards:
        try:
            terminate_shard(shard)
        except RunnerRefusal as error:
            if first_error is None:
                first_error = error
        finally:
            if shard.started_at is not None and shard.elapsed is None:
                shard.elapsed = time.monotonic() - shard.started_at
            if shard.exit_code is None:
                shard.exit_code = TIMEOUT_EXIT
            close_shard_handles(shard)

    if first_error is not None:
        raise first_error


def run_shards(
    phpunit: Path, jobs: int, deadline: float, heartbeat: float,
    profile: bool = False, requested: list[int] | None = None,
) -> list[Shard]:
    declared = declared_residue()
    cache_root = Path(tempfile.mkdtemp(prefix="qmx-phpunit-aggregate-"))
    shards = [
        Shard(suite, cache_root / f"{suite}.stdout", cache_root / f"{suite}.stderr") for suite in SUITES
    ]
    pending = list(shards)
    running: list[Shard] = []
    requested = [] if requested is None else requested
    # The first pulse confirms that the shard phase has actually started; later
    # pulses distinguish a long but live run from a runner stalled before launch.
    next_heartbeat = time.monotonic()

    try:
        try:
            while pending or running:
                raise_if_cancelled(requested)
                if time.monotonic() >= deadline:
                    for shard in pending:
                        shard.stdout_path.write_text("", encoding="utf-8")
                        shard.stderr_path.write_text("not started: aggregate deadline expired\n", encoding="utf-8")
                        shard.exit_code = TIMEOUT_EXIT
                    break

                while pending and len(running) < jobs:
                    raise_if_cancelled(requested)
                    shard = pending.pop(0)
                    try:
                        start_shard(phpunit, shard, cache_root, profile)
                    except OSError as error:
                        shard.stdout_path.write_text("", encoding="utf-8")
                        shard.stderr_path.write_text(f"could not start PHPUnit: {error}\n", encoding="utf-8")
                        shard.exit_code = REFUSAL_EXIT
                        continue
                    running.append(shard)
                    raise_if_cancelled(requested)

                for shard in list(running):
                    assert shard.process is not None
                    exit_code = shard.process.poll()
                    if exit_code is None:
                        continue
                    shard.exit_code = exit_code
                    if shard.started_at is not None:
                        shard.elapsed = time.monotonic() - shard.started_at
                    close_shard_handles(shard)
                    judge_shard_working_directory(shard)
                    running.remove(shard)

                now = time.monotonic()
                if running and now >= next_heartbeat:
                    names = ", ".join(shard.suite for shard in running)
                    print(f"[phpunit-aggregate] still running: {names}", file=sys.stderr, flush=True)
                    next_heartbeat = now + heartbeat
                if running:
                    time.sleep(min(0.05, max(0.0, deadline - time.monotonic())))
        finally:
            cause = sys.exc_info()[1]
            try:
                terminate_shards(running)
            except RunnerRefusal as error:
                reason = cause if cause is not None else "aggregate deadline expired"
                raise RunnerRefusal(f"{reason}; shard cleanup: {error}") from error

        publish_shards(shards)
        judge_declared_residue(shards, declared)
        if profile:
            publish_profile(shards, cache_root)
        raise_if_cancelled(requested)
        return shards
    finally:
        shutil.rmtree(cache_root, ignore_errors=True)


def publish_shards(shards: Sequence[Shard]) -> None:
    for shard in shards:
        assert shard.exit_code is not None
        print(f"===== PHPUnit suite: {shard.suite} (exit {shard.exit_code}) =====")
        print("--- stdout ---")
        sys.stdout.write(shard.stdout_path.read_text(encoding="utf-8", errors="replace"))
        if not shard.stdout_path.read_bytes().endswith(b"\n"):
            print()
        print("--- stderr ---")
        sys.stdout.write(shard.stderr_path.read_text(encoding="utf-8", errors="replace"))
        if not shard.stderr_path.read_bytes().endswith(b"\n"):
            print()


def publish_profile(shards: Sequence[Shard], cache_root: Path) -> None:
    successful = all(shard.exit_code == 0 for shard in shards)
    cases: list[tuple[float, str, str]] = []
    errors: list[str] = []
    print("[phpunit-profile] shard wall times:")
    for shard in shards:
        duration = "not started" if shard.elapsed is None else f"{shard.elapsed:.3f}s"
        print(f"[phpunit-profile] {shard.suite}: {duration} (exit {shard.exit_code})")
        path = cache_root / shard.suite / "junit.xml"
        try:
            cases.extend(read_junit_cases(path, shard.suite))
        except RunnerRefusal as error:
            errors.append(str(error))

    for error in errors:
        print(f"[phpunit-profile] {error}", file=sys.stderr)
    if errors or not successful:
        print(f"[phpunit-profile] partial measurement: {len(cases)} readable cases; no complete top-30 claim")
        if successful:
            raise RunnerRefusal("enabled PHPUnit profile is incomplete")
        return

    print(f"[phpunit-profile] top 30 measured cases ({len(cases)} total):")
    for duration, suite, name in sorted(cases, key=lambda row: (-row[0], row[1], row[2]))[:30]:
        print(f"[phpunit-profile] {duration:.3f}s {suite} {name}")


def read_junit_cases(path: Path, suite: str) -> list[tuple[float, str, str]]:
    try:
        root = ET.parse(path).getroot()
    except (OSError, ET.ParseError) as error:
        raise RunnerRefusal(f"{suite} JUnit unavailable or malformed: {error}") from error
    if root.tag not in ("testsuites", "testsuite"):
        raise RunnerRefusal(f"{suite} JUnit has unexpected root {root.tag!r}")

    for test_suite in root.iter("testsuite"):
        try:
            declared_count = int(test_suite.get("tests", ""))
        except ValueError as error:
            raise RunnerRefusal(f"{suite} JUnit has an invalid declared testcase count") from error
        measured_count = sum(1 for _ in test_suite.iter("testcase"))
        if declared_count != measured_count:
            raise RunnerRefusal(f"{suite} JUnit testcase count is {measured_count}, declared {declared_count}")

    cases: list[tuple[float, str, str]] = []
    for testcase in root.iter("testcase"):
        name = testcase.get("name")
        class_name = testcase.get("class") or testcase.get("classname")
        value = testcase.get("time")
        if not name or not class_name or value is None:
            raise RunnerRefusal(f"{suite} JUnit has a testcase without name, class or time")
        try:
            duration = float(value)
        except ValueError as error:
            raise RunnerRefusal(f"{suite} JUnit has a nonnumeric testcase time") from error
        if not math.isfinite(duration) or duration < 0:
            raise RunnerRefusal(f"{suite} JUnit has an invalid testcase time")
        cases.append((duration, suite, f"{class_name}::{name}"))
    if not cases:
        raise RunnerRefusal(f"{suite} JUnit contains no testcases")
    return cases


def main(arguments: Sequence[str] | None = None) -> int:
    args = parse_arguments(sys.argv[1:] if arguments is None else arguments)
    profile = os.environ.get("QMX_PHPUNIT_PROFILE") == "1"
    if args.print_commands:
        if args.cache_root is None:
            print("phpunit aggregate refusal: --print-commands needs --cache-root", file=sys.stderr)
            return REFUSAL_EXIT
        json.dump(
            {
                "phpunit": str(args.phpunit),
                "configuration": str(CONFIGURATION),
                "commands": printable_commands(args.phpunit, args.cache_root, profile),
            },
            sys.stdout,
            indent=2,
        )
        sys.stdout.write("\n")
        return 0
    if os.name != "posix":
        print("phpunit aggregate refusal: isolated process groups require a POSIX platform", file=sys.stderr)
        return REFUSAL_EXIT
    requested: list[int] = []
    previous_handlers = {signum: signal.getsignal(signum) for signum in (signal.SIGINT, signal.SIGTERM)}

    def request_cancellation(signum: int, _frame: object) -> None:
        if not requested:
            requested.append(signum)

    for signum in previous_handlers:
        signal.signal(signum, request_cancellation)

    deadline = time.monotonic() + args.timeout
    discovery_started = time.monotonic()
    try:
        discover_partition(args.phpunit, deadline, requested)
        if profile:
            print(f"[phpunit-profile] discovery wall time: {time.monotonic() - discovery_started:.3f}s")
        shard_phase_started = time.monotonic()
        shard_phase_completed = False
        try:
            shards = run_shards(args.phpunit, args.jobs, deadline, args.heartbeat, profile, requested)
            shard_phase_completed = True
        finally:
            if profile:
                suffix = "" if shard_phase_completed else " (partial)"
                print(f"[phpunit-profile] shard phase wall time: {time.monotonic() - shard_phase_started:.3f}s{suffix}")
    except RunnerCancelled as error:
        print(f"phpunit aggregate cancelled: {error}", file=sys.stderr)
        return 128 + error.signum
    except RunnerRefusal as error:
        if profile and 'shard_phase_started' not in locals():
            print(f"[phpunit-profile] discovery incomplete after {time.monotonic() - discovery_started:.3f}s")
        print(f"phpunit aggregate refusal: {error}", file=sys.stderr)
        return REFUSAL_EXIT
    finally:
        for signum, handler in previous_handlers.items():
            signal.signal(signum, handler)

    return 0 if all(shard.exit_code == 0 for shard in shards) else 1


if __name__ == "__main__":
    raise SystemExit(main())
