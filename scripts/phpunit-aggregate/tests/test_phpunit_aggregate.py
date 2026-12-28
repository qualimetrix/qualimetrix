#!/usr/bin/env python3
"""Focused contract tests for the parallel PHPUnit aggregate runner."""

from __future__ import annotations

import errno
import json
import importlib.util
import os
import signal
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path
from unittest import mock


TEST_ROOT = Path(__file__).parent
PROJECT_ROOT = TEST_ROOT.parents[2]
RUNNER = PROJECT_ROOT / "scripts/phpunit-aggregate.py"
FAKE_PHPUNIT = TEST_ROOT / "Fixtures/fake_phpunit.py"
SUITES = ("Unit", "Integration", "Functional", "Infrastructure", "Tooling", "Governance")


def load_runner_module():
    specification = importlib.util.spec_from_file_location("qmx_phpunit_aggregate", RUNNER)
    assert specification is not None and specification.loader is not None
    module = importlib.util.module_from_spec(specification)
    sys.modules[specification.name] = module
    specification.loader.exec_module(module)
    return module


def complete_configuration() -> dict[str, object]:
    suites = {
        suite: [f"Example\\{suite}Test::itRuns"]
        for suite in SUITES
    }
    suites["Governance"].extend(load_runner_module().DISCOVERY_GUARDS)
    return {
        "aggregate": [identifier for identifiers in suites.values() for identifier in identifiers],
        "suites": suites,
    }


class GroupCleanupTest(unittest.TestCase):
    def setUp(self):
        self.runner = load_runner_module()
        self.process = mock.Mock(pid=42)
        self.runner.os = mock.Mock()
        self.killpg = self.runner.os.killpg
        self.runner.time = mock.Mock()
        self.elapsed = 0.0
        self.runner.time.monotonic.side_effect = lambda: self.elapsed
        self.runner.time.sleep.side_effect = self.advance
        self.denied = PermissionError(errno.EPERM, "denied")
        self.gone = ProcessLookupError(errno.ESRCH, "gone")

    def advance(self, seconds):
        self.assertGreater(seconds, 0)
        self.elapsed += seconds
        self.assertLessEqual(self.elapsed, 1.0)

    def cleanup_group(self):
        self.runner.terminate_process_group(self.process, self.process.pid)

    def test_reaps_a_zombie_leader_after_term_refusal(self):
        self.killpg.side_effect = [self.denied, self.denied, self.gone]
        self.cleanup_group()
        self.assertTrue(self.process.poll.called)
        self.assertEqual([mock.call(42, signal.SIGTERM), mock.call(42, 0), mock.call(42, 0)],
                         self.killpg.call_args_list)

    def test_verifies_disappearance_after_kill_even_when_the_leader_exited(self):
        for result in (None, self.denied):
            with self.subTest(result=result):
                self.killpg.reset_mock()
                self.killpg.side_effect = [None, result, self.denied, self.gone]
                self.cleanup_group()
                self.assertEqual([mock.call(42, signal.SIGTERM), mock.call(42, signal.SIGKILL),
                                  mock.call(42, 0), mock.call(42, 0)], self.killpg.call_args_list)

    def test_never_signals_a_vanished_group_again(self):
        self.killpg.side_effect = self.gone
        self.cleanup_group()
        self.killpg.assert_called_once_with(42, signal.SIGTERM)
        self.process.wait.assert_called_once_with(timeout=2)

    def test_refuses_a_lingering_group_after_escalation(self):
        self.process.wait.side_effect = [subprocess.TimeoutExpired("leader", 2), 0]
        self.killpg.return_value = None
        with self.assertRaisesRegex(self.runner.RunnerRefusal, "group 42"):
            self.cleanup_group()
        self.assertEqual([mock.call(timeout=2)] * 2, self.process.wait.call_args_list)
        self.assertEqual(1.0, self.elapsed)

    def test_refuses_persistent_denial_with_listing_context(self):
        self.killpg.side_effect = self.denied
        with mock.patch.object(self.runner.subprocess, "Popen", return_value=self.process):
            with self.assertRaisesRegex(self.runner.RunnerRefusal, "SIGINT.*group 42.*denied"):
                self.runner.run_listing(Path("fake"), None, 2, [signal.SIGINT])
        self.assertEqual(1.0, self.elapsed)

    def test_refuses_unexpected_errors_immediately(self):
        for preceding in ([], [None], [None, None]):
            with self.subTest(preceding=preceding):
                self.killpg.side_effect = [*preceding, OSError(errno.EINVAL, "unexpected")]
                with self.assertRaisesRegex(self.runner.RunnerRefusal, "group 42.*unexpected"):
                    self.cleanup_group()
                self.assertEqual(0, self.elapsed)


class PhpunitAggregateTest(unittest.TestCase):
    def test_executes_each_shard_in_an_empty_directory_outside_the_repository(self):
        with tempfile.TemporaryDirectory(prefix="qmx-phpunit-cwd-record-") as directory:
            records_path = Path(directory)
            completed = self.run_runner(complete_configuration(), record_directory=records_path)
            records = [json.loads((records_path / f"{suite}.json").read_text()) for suite in SUITES]
        self.assertEqual(0, completed.returncode, completed.stderr)
        working_directories = [Path(record["cwd"]) for record in records]
        self.assertEqual(len(SUITES), len(set(working_directories)))
        self.assertTrue(all(not path.is_relative_to(PROJECT_ROOT) for path in working_directories))
        self.assertTrue(all(not path.exists() for path in working_directories))

    def test_refuses_residue_in_the_shard_directory_even_when_declared_for_the_execution_window(self):
        configuration = complete_configuration()
        configuration["run"] = {"Unit": {"cwd_entries": [".qmx-cache"], "residue": [".qmx-cache"]}}
        completed = self.run_runner(configuration, declared_residue=(".qmx-cache",))
        self.assertNotEqual(0, completed.returncode)
        self.assertIn("shard cwd not empty: .qmx-cache", completed.stdout)

    def test_judges_declared_residue_freshness_from_the_union_of_every_suite(self):
        configuration = complete_configuration()
        configuration["run"] = {suite: {"residue": []} for suite in SUITES}
        configuration["run"]["Governance"] = {"residue": [".qmx-cache"]}
        completed = self.run_runner(configuration, declared_residue=(".qmx-cache",))
        self.assertEqual(0, completed.returncode, completed.stderr)
        self.assertIn("Governance declared residue: .qmx-cache", completed.stdout)

        configuration["run"]["Governance"] = {"residue": []}
        stale = self.run_runner(configuration, declared_residue=(".qmx-cache",))
        self.assertEqual(2, stale.returncode)
        self.assertIn("stale declared residue .qmx-cache", stale.stderr)

    def test_refuses_missing_residue_observations_after_success(self):
        configuration = complete_configuration()
        configuration["run"] = {"Functional": {"missing_residue_report": True}}
        completed = self.run_runner(configuration)
        self.assertEqual(2, completed.returncode)
        self.assertIn("Functional: cannot read suite residue report", completed.stderr)

    def test_refuses_an_undeclared_residue_observation(self):
        configuration = complete_configuration()
        configuration["run"] = {"Unit": {"residue": ["unexpected"]}}
        completed = self.run_runner(configuration)
        self.assertEqual(2, completed.returncode)
        self.assertIn("Unit: undeclared suite residue report", completed.stderr)

    def test_does_not_judge_freshness_from_an_incomplete_failed_run(self):
        configuration = complete_configuration()
        configuration["run"] = {suite: {"residue": []} for suite in SUITES}
        configuration["run"]["Unit"]["exit"] = 1
        completed = self.run_runner(configuration, declared_residue=(".qmx-cache",))
        self.assertEqual(1, completed.returncode)
        self.assertNotIn("stale declared residue", completed.stderr)

    def test_refuses_malformed_residue_declarations_and_accepts_an_empty_population(self):
        runner = load_runner_module()
        with tempfile.TemporaryDirectory(prefix="qmx-residue-declaration-") as directory:
            path = Path(directory) / "declared.tsv"
            for body in ("entry\treason\ncache/entry\tmechanism\n", "entry\treason\ncache\t \n"):
                path.write_text(body)
                with self.assertRaises(runner.RunnerRefusal):
                    runner.declared_residue(path)
            path.write_text("entry\treason\n")
            self.assertEqual(set(), runner.declared_residue(path))

    def test_shard_command_always_uses_the_configuration_and_never_disables_the_window(self):
        runner = load_runner_module()
        for suite in SUITES:
            command = runner.shard_command(FAKE_PHPUNIT, suite, Path("/tmp") / suite)
            self.assertIn(f"--configuration={PROJECT_ROOT / 'phpunit.xml.dist'}", command)
            bypasses = {"--no-extensions", "--no-configuration", "--bootstrap", "--do-not-fail-on-phpunit-warning"}
            self.assertFalse(any(argument.split("=", 1)[0] in bypasses for argument in command))

    def run_runner(
        self,
        configuration: dict[str, object],
        *arguments: str,
        record_directory: Path | None = None,
        profile: bool = False,
        declared_residue: tuple[str, ...] | None = None,
    ) -> subprocess.CompletedProcess[str]:
        with tempfile.TemporaryDirectory(prefix="qmx-phpunit-aggregate-test-") as directory:
            runner_path = RUNNER
            if declared_residue is not None:
                runner_path = Path(directory) / "scripts/phpunit-aggregate.py"
                runner_path.parent.mkdir()
                runner_path.write_text(RUNNER.read_text(encoding="utf-8"), encoding="utf-8")
                declaration_path = Path(directory) / "tests/TestSupport/WorkingDirectory/declared-residue.tsv"
                declaration_path.parent.mkdir(parents=True)
                declaration_path.write_text(
                    "entry\treason\n" + "".join(f"{entry}\tSynthetic residue fixture\n" for entry in declared_residue),
                    encoding="utf-8",
                )
            configuration_path = Path(directory) / "configuration.json"
            configuration_path.write_text(json.dumps(configuration), encoding="utf-8")
            environment = os.environ.copy()
            environment["FAKE_PHPUNIT_CONFIGURATION"] = configuration_path.read_text(encoding="utf-8")
            environment.pop("QMX_PHPUNIT_PROFILE", None)
            if profile:
                environment["QMX_PHPUNIT_PROFILE"] = "1"
            if record_directory is not None:
                environment["FAKE_PHPUNIT_RECORD_DIRECTORY"] = str(record_directory)
            return subprocess.run(
                [
                    sys.executable,
                    str(runner_path),
                    f"--phpunit={FAKE_PHPUNIT}",
                    "--heartbeat=0.01",
                    *arguments,
                ],
                cwd=PROJECT_ROOT,
                env=environment,
                capture_output=True,
                text=True,
                check=False,
                timeout=10,
            )

    def test_refuses_a_consistent_partition_missing_any_discovery_guard(self):
        guards = load_runner_module().DISCOVERY_GUARDS
        self.assertEqual(2, len(guards))
        for guard in guards:
            with self.subTest(guard=guard):
                configuration = complete_configuration()
                configuration["aggregate"].remove(guard)
                configuration["suites"]["Governance"].remove(guard)

                completed = self.run_runner(configuration)

                self.assertEqual(2, completed.returncode)
                self.assertIn(f"missing the discovery guard: {guard}", completed.stderr)
                self.assertNotIn("stdout", completed.stdout)

    def test_refuses_union_mismatch_before_any_suite_runs(self):
        configuration = complete_configuration()
        configuration["aggregate"] = ["Example\\UnitTest::itRuns"]

        completed = self.run_runner(configuration)

        self.assertEqual(2, completed.returncode)
        self.assertIn("PHPUnit suite partition mismatch", completed.stderr)
        self.assertIn("unexpected=Example\\FunctionalTest::itRuns", completed.stderr)
        self.assertNotIn("stdout", completed.stdout)

    def test_refuses_duplicate_identifiers_across_suites(self):
        configuration = complete_configuration()
        suites = configuration["suites"]
        assert isinstance(suites, dict)
        suites["Functional"] = ["Example\\UnitTest::itRuns"]
        configuration["aggregate"] = [
            "Example\\UnitTest::itRuns",
            "Example\\IntegrationTest::itRuns",
            "Example\\InfrastructureTest::itRuns",
            "Example\\GovernanceTest::itRuns",
        ]

        completed = self.run_runner(configuration)

        self.assertEqual(2, completed.returncode)
        self.assertIn("overlaps=Example\\UnitTest::itRuns (Unit, Functional)", completed.stderr)

    def test_refuses_an_unparseable_phpunit_listing_before_any_suite_runs(self):
        configuration = complete_configuration()
        configuration["malformed_listing"] = True

        completed = self.run_runner(configuration)

        self.assertEqual(2, completed.returncode)
        self.assertIn("cannot parse test list", completed.stderr)
        self.assertNotIn("stdout", completed.stdout)

    def test_propagates_a_nonzero_shard_exit_after_publishing_every_suite(self):
        configuration = complete_configuration()
        configuration["run"] = {
            "Unit": {"stdout": "unit output", "stderr": "unit diagnostics"},
            "Integration": {"stdout": "integration output", "exit": 7},
            "Functional": {"stdout": "functional output"},
            "Infrastructure": {"stdout": "infrastructure output"},
            "Governance": {"stdout": "governance output"},
        }

        completed = self.run_runner(configuration)

        self.assertEqual(1, completed.returncode)
        self.assertIn("===== PHPUnit suite: Integration (exit 7) =====", completed.stdout)
        self.assertIn("unit diagnostics", completed.stdout)
        self.assertIn("infrastructure output", completed.stdout)

    def test_publishes_captured_output_in_phpunit_suite_order_not_completion_order(self):
        configuration = complete_configuration()
        configuration["run"] = {
            "Unit": {"stdout": "unit", "sleep": 0.12},
            "Integration": {"stdout": "integration", "sleep": 0.08},
            "Functional": {"stdout": "functional", "sleep": 0.04},
            "Infrastructure": {"stdout": "infrastructure", "sleep": 0.01},
            "Governance": {"stdout": "governance", "sleep": 0.02},
        }

        completed = self.run_runner(configuration, f"--jobs={len(SUITES)}", "--timeout=2")

        self.assertEqual(0, completed.returncode, completed.stderr)
        positions = [completed.stdout.index(f"===== PHPUnit suite: {suite}") for suite in SUITES]
        self.assertEqual(positions, sorted(positions))
        self.assertLess(completed.stdout.index("unit\n"), completed.stdout.index("infrastructure\n"))

    def test_gives_each_shard_a_distinct_cache_that_is_removed_after_publication(self):
        configuration = complete_configuration()
        with tempfile.TemporaryDirectory(prefix="qmx-phpunit-cache-record-") as directory:
            record_directory = Path(directory)
            completed = self.run_runner(configuration, record_directory=record_directory)
            records = [
                json.loads((record_directory / f"{suite}.json").read_text(encoding="utf-8"))
                for suite in SUITES
            ]

        self.assertEqual(0, completed.returncode, completed.stderr)
        cache_directories = [record["cache_directory"] for record in records]
        self.assertEqual(len(SUITES), len(set(cache_directories)))
        self.assertTrue(all(not Path(cache_directory).exists() for cache_directory in cache_directories))
        self.assertTrue(all(not any(arg.startswith("--log-junit=") for arg in record["arguments"]) for record in records))

    def test_profile_keeps_suite_selection_and_reports_measured_cases(self):
        configuration = complete_configuration()
        configuration["run"] = {"Tooling": {"case_time": 2.5}}
        with tempfile.TemporaryDirectory(prefix="qmx-phpunit-profile-record-") as directory:
            record_directory = Path(directory)
            completed = self.run_runner(configuration, record_directory=record_directory, profile=True)
            records = [json.loads((record_directory / f"{suite}.json").read_text(encoding="utf-8")) for suite in SUITES]

        self.assertEqual(0, completed.returncode, completed.stderr)
        self.assertIn("discovery wall time:", completed.stdout)
        self.assertIn("shard phase wall time:", completed.stdout)
        self.assertIn("2.500s Tooling Example\\ToolingTest::itRuns", completed.stdout)
        self.assertTrue(all(any(arg.startswith("--log-junit=") for arg in record["arguments"]) for record in records))
        self.assertTrue(all(not Path(record["cache_directory"]).exists() for record in records))

    def test_profile_refuses_missing_junit_only_after_success(self):
        configuration = complete_configuration()
        configuration["run"] = {"Tooling": {"junit": "missing"}}

        successful = self.run_runner(configuration, profile=True)
        self.assertEqual(2, successful.returncode)
        self.assertIn("enabled PHPUnit profile is incomplete", successful.stderr)
        self.assertIn("partial measurement", successful.stdout)

        configuration["run"]["Tooling"]["exit"] = 7
        failed = self.run_runner(configuration, profile=True)
        self.assertEqual(1, failed.returncode)
        self.assertIn("partial measurement", failed.stdout)
        self.assertNotIn("enabled PHPUnit profile is incomplete", failed.stderr)

    def test_profile_refuses_a_junit_population_smaller_than_its_declared_count(self):
        runner = load_runner_module()
        with tempfile.TemporaryDirectory(prefix="qmx-profile-count-") as directory:
            path = Path(directory) / "junit.xml"
            path.write_text('<testsuites><testsuite tests="2"><testcase class="Example" name="itRuns" time="0.1"/></testsuite></testsuites>', encoding="utf-8")
            with self.assertRaisesRegex(runner.RunnerRefusal, "testcase count"):
                runner.read_junit_cases(path, "Unit")

    def test_records_elapsed_time_for_a_started_shard_that_is_terminated(self):
        runner = load_runner_module()
        shard = runner.Shard("Unit", Path("Unit.stdout"), Path("Unit.stderr"), started_at=100.0)
        with mock.patch.object(runner, "terminate_shard"), mock.patch.object(runner.time, "monotonic", return_value=103.0):
            runner.terminate_shards([shard])
        self.assertEqual(runner.TIMEOUT_EXIT, shard.exit_code)
        self.assertEqual(3.0, shard.elapsed)

    def test_terminates_overdue_shards_and_cleans_up_before_returning(self):
        configuration = complete_configuration()
        configuration["run"] = {suite: {"sleep": 30} for suite in SUITES}

        completed = self.run_runner(configuration, "--timeout=5", f"--jobs={len(SUITES)}")

        self.assertEqual(1, completed.returncode)
        self.assertIn("===== PHPUnit suite: Unit (exit 124) =====", completed.stdout)
        self.assertIn("still running:", completed.stderr)

    def test_timeout_kills_a_term_ignoring_child_in_the_shard_process_group(self):
        configuration = complete_configuration()
        configuration["run"] = {
            "Unit": {"sleep": 30, "spawn_term_ignoring_child": True},
            "Integration": {"sleep": 30},
            "Functional": {"sleep": 30},
            "Infrastructure": {"sleep": 30},
            "Governance": {"sleep": 30},
        }
        with tempfile.TemporaryDirectory(prefix="qmx-phpunit-child-record-") as directory:
            record_directory = Path(directory)
            completed = self.run_runner(
                configuration,
                "--timeout=2",
                f"--jobs={len(SUITES)}",
                record_directory=record_directory,
            )
            child_pid = int((record_directory / "Unit.child-pid").read_text(encoding="utf-8"))

        self.assertEqual(1, completed.returncode, completed.stderr)
        deadline = time.monotonic() + 1
        while process_exists(child_pid) and time.monotonic() < deadline:
            time.sleep(0.02)
        self.assertFalse(process_exists(child_pid), f"timeout left child process {child_pid} alive")

    def test_sigint_during_listing_reaps_its_group_and_term_ignoring_child(self):
        self.assert_cancellation_during_listing(signal.SIGINT)

    def test_sigterm_during_listing_reaps_its_group_and_term_ignoring_child(self):
        self.assert_cancellation_during_listing(signal.SIGTERM)

    def test_sigint_during_shards_reaps_every_group_and_term_ignoring_child(self):
        self.assert_cancellation_during_shards(signal.SIGINT)

    def test_sigterm_during_shards_reaps_every_group_and_term_ignoring_child(self):
        self.assert_cancellation_during_shards(signal.SIGTERM)

    def assert_cancellation_during_listing(self, signum: int) -> None:
        configuration = complete_configuration()
        configuration["list_sleep"] = 30
        configuration["list_spawn_term_ignoring_child"] = True
        with tempfile.TemporaryDirectory(prefix="qmx-list-cancel-") as directory:
            record_directory = Path(directory)
            environment = os.environ.copy()
            environment["FAKE_PHPUNIT_CONFIGURATION"] = json.dumps(configuration)
            environment["FAKE_PHPUNIT_RECORD_DIRECTORY"] = str(record_directory)
            process = subprocess.Popen(
                [sys.executable, str(RUNNER), f"--phpunit={FAKE_PHPUNIT}"],
                cwd=PROJECT_ROOT, env=environment, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                text=True, start_new_session=True,
            )
            pids: list[int] = []
            try:
                self.wait_for_records(record_directory / "list.pid", record_directory / "list.child-pid")
                pids = [int((record_directory / name).read_text(encoding="utf-8")) for name in ("list.pid", "list.child-pid")]
                process.send_signal(signum)
                stdout, stderr = process.communicate(timeout=8)
                self.assertEqual(128 + signum, process.returncode, (stdout, stderr))
                self.assertIn(f"cancelled: received {signal.Signals(signum).name}", stderr)
                self.assert_processes_gone(pids)
            finally:
                self.kill_leftovers(process, pids)

    def assert_cancellation_during_shards(self, signum: int) -> None:
        configuration = complete_configuration()
        configuration["run"] = {
            suite: {"sleep": 30, "spawn_term_ignoring_child": suite == "Unit"}
            for suite in SUITES
        }
        with tempfile.TemporaryDirectory(prefix="qmx-shard-cancel-") as directory:
            record_directory = Path(directory)
            environment = os.environ.copy()
            environment["FAKE_PHPUNIT_CONFIGURATION"] = json.dumps(configuration)
            environment["FAKE_PHPUNIT_RECORD_DIRECTORY"] = str(record_directory)
            process = subprocess.Popen(
                [sys.executable, str(RUNNER), f"--phpunit={FAKE_PHPUNIT}"],
                cwd=PROJECT_ROOT, env=environment, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                text=True, start_new_session=True,
            )
            pids: list[int] = []
            try:
                self.wait_for_records(
                    *(record_directory / f"{suite}.json" for suite in SUITES),
                    record_directory / "Unit.child-pid",
                )
                pids = [
                    json.loads((record_directory / f"{suite}.json").read_text(encoding="utf-8"))["pid"]
                    for suite in SUITES
                ]
                pids.append(int((record_directory / "Unit.child-pid").read_text(encoding="utf-8")))
                process.send_signal(signum)
                stdout, stderr = process.communicate(timeout=8)
                self.assertEqual(128 + signum, process.returncode, (stdout, stderr))
                self.assertIn(f"cancelled: received {signal.Signals(signum).name}", stderr)
                self.assert_processes_gone(pids)
            finally:
                self.kill_leftovers(process, pids)

    def wait_for_records(self, *paths: Path) -> None:
        deadline = time.monotonic() + 4
        while not all(path.exists() for path in paths) and time.monotonic() < deadline:
            time.sleep(0.02)
        self.assertTrue(all(path.exists() for path in paths), [str(path) for path in paths if not path.exists()])

    def assert_processes_gone(self, pids: list[int]) -> None:
        deadline = time.monotonic() + 2
        while any(process_exists(pid) for pid in pids) and time.monotonic() < deadline:
            time.sleep(0.02)
        self.assertEqual([], [pid for pid in pids if process_exists(pid)])

    def kill_leftovers(self, process: subprocess.Popen[str], pids: list[int]) -> None:
        if process.poll() is None:
            os.killpg(process.pid, signal.SIGKILL)
            process.wait(timeout=2)
        for pid in pids:
            if process_exists(pid):
                try:
                    os.killpg(pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass

    def test_printed_commands_are_built_by_the_function_that_starts_a_shard(self):
        """A printed command a reader trusts has to be the command that runs.

        Spying on shard_command proves both paths go through it, and comparing
        the printed argv with what Popen was handed proves nothing was added on
        the way out.
        """
        runner = load_runner_module()
        original = runner.shard_command
        callers: list[str] = []

        def spy(phpunit, suite, cache_directory):
            callers.append(suite)
            return original(phpunit, suite, cache_directory)

        phpunit = Path("vendor/bin/phpunit")
        with tempfile.TemporaryDirectory(prefix="qmx-shard-command-") as directory:
            cache_root = Path(directory)
            shard = runner.Shard("Unit", cache_root / "Unit.stdout", cache_root / "Unit.stderr")
            with mock.patch.object(runner, "shard_command", side_effect=spy):
                printed = runner.printable_commands(phpunit, cache_root)
                with mock.patch.object(runner.subprocess, "Popen") as popen:
                    runner.start_shard(phpunit, shard, cache_root)
            runner.close_shard_handles(shard)

        self.assertEqual([*SUITES, "Unit"], callers)
        self.assertEqual(printed["Unit"], popen.call_args.args[0])

    def test_print_commands_writes_json_for_every_suite_and_runs_nothing(self):
        with tempfile.TemporaryDirectory(prefix="qmx-print-commands-") as directory:
            completed = subprocess.run(
                [
                    sys.executable,
                    str(RUNNER),
                    f"--phpunit={FAKE_PHPUNIT}",
                    "--print-commands",
                    f"--cache-root={directory}",
                ],
                cwd=PROJECT_ROOT,
                capture_output=True,
                text=True,
                check=False,
                timeout=10,
            )

        self.assertEqual(0, completed.returncode, completed.stderr)
        self.assertEqual("", completed.stderr)
        printed = json.loads(completed.stdout)
        self.assertEqual(str(FAKE_PHPUNIT), printed["phpunit"])
        self.assertEqual(list(SUITES), list(printed["commands"]))
        for suite, command in printed["commands"].items():
            self.assertEqual(str(FAKE_PHPUNIT), command[0])
            self.assertIn(f"--testsuite={suite}", command)

    def test_print_commands_in_profile_mode_names_the_junit_each_shard_would_write(self):
        with tempfile.TemporaryDirectory(prefix="qmx-print-profile-") as directory:
            environment = os.environ.copy()
            environment["QMX_PHPUNIT_PROFILE"] = "1"
            completed = subprocess.run(
                [sys.executable, str(RUNNER), f"--phpunit={FAKE_PHPUNIT}",
                 "--print-commands", f"--cache-root={directory}"],
                cwd=PROJECT_ROOT, env=environment, capture_output=True, text=True, check=False, timeout=10,
            )

            self.assertEqual(0, completed.returncode, completed.stderr)
            printed = json.loads(completed.stdout)
            for suite, command in printed["commands"].items():
                self.assertIn(f"--log-junit={directory}/{suite}/junit.xml", command)

    def test_both_command_builders_select_from_one_argument_tuple(self):
        """The partition proof and the shard must not select differently.

        The runner builds two commands: one lists tests to prove the suites
        partition the aggregate, the other runs a shard. A selecting argument
        added to only one of them would prove coverage over a set nobody runs,
        or run a set nobody proved. Stripping the one argument each adds leaves
        two identical lists, which is the property.
        """
        runner = load_runner_module()
        phpunit = Path("vendor/bin/phpunit")
        cache_directory = Path("/tmp/qmx-cache/Unit")

        listing = [
            argument
            for argument in runner.list_command(phpunit, "Unit")
            if argument != "--list-tests"
        ]
        shard = [
            argument
            for argument in runner.shard_command(phpunit, "Unit", cache_directory)
            if not argument.startswith("--cache-directory=")
        ]

        self.assertEqual(listing, shard)

    def test_phpunit_excludes_each_dedicated_group_and_keeps_ordinary_cases(self):
        runner = load_runner_module()
        with tempfile.TemporaryDirectory(prefix="qmx-group-selection-") as directory:
            fixture = Path(directory) / "GroupSelectionTest.php"
            fixture.write_text("""<?php
namespace AggregateFixture;
use PHPUnit\\Framework\\Attributes\\{Group, Test};
use PHPUnit\\Framework\\TestCase;
final class GroupSelectionTest extends TestCase {
    #[Test] public function itRunsOrdinaryCases(): void {}
    #[Test, Group('benchmark')] public function itRunsBenchmarks(): void {}
    #[Test, Group('finding-gate-e2e')] public function itRunsGateCapture(): void {}
}
""", encoding="utf-8")
            completed = subprocess.run(
                [*runner.list_command(PROJECT_ROOT / "vendor/bin/phpunit", None), str(fixture)],
                cwd=PROJECT_ROOT, capture_output=True, text=True, check=False, timeout=10,
            )
        self.assertEqual(0, completed.returncode, completed.stderr)
        cases = [line.strip() for line in completed.stdout.splitlines() if line.startswith(" - ")]
        self.assertEqual(["- AggregateFixture\\GroupSelectionTest::itRunsOrdinaryCases"], cases)

    def test_every_command_names_the_configuration_instead_of_searching_for_it(self):
        """A local phpunit.xml outranks phpunit.xml.dist in PHPUnit's search.

        That file is git-ignored, so leaving the choice to PHPUnit would let a
        developer's tree run one configuration while CI ran another, both green.
        """
        runner = load_runner_module()
        phpunit = Path("vendor/bin/phpunit")
        expected = f"--configuration={PROJECT_ROOT / 'phpunit.xml.dist'}"

        self.assertIn(expected, runner.list_command(phpunit, None))
        self.assertIn(expected, runner.list_command(phpunit, "Unit"))
        for suite, command in runner.printable_commands(phpunit, Path("/tmp/qmx-cache")).items():
            self.assertIn(expected, command, suite)

    def test_print_commands_names_the_configuration_it_passes(self):
        with tempfile.TemporaryDirectory(prefix="qmx-print-configuration-") as directory:
            completed = subprocess.run(
                [
                    sys.executable,
                    str(RUNNER),
                    f"--phpunit={FAKE_PHPUNIT}",
                    "--print-commands",
                    f"--cache-root={directory}",
                ],
                cwd=PROJECT_ROOT,
                capture_output=True,
                text=True,
                check=False,
                timeout=10,
            )

        self.assertEqual(0, completed.returncode, completed.stderr)
        printed = json.loads(completed.stdout)
        self.assertEqual(str(PROJECT_ROOT / "phpunit.xml.dist"), printed["configuration"])
        for suite, command in printed["commands"].items():
            self.assertIn(f"--configuration={printed['configuration']}", command, suite)

    def test_print_commands_refuses_without_a_cache_root(self):
        completed = subprocess.run(
            [sys.executable, str(RUNNER), f"--phpunit={FAKE_PHPUNIT}", "--print-commands"],
            cwd=PROJECT_ROOT,
            capture_output=True,
            text=True,
            check=False,
            timeout=10,
        )

        self.assertEqual(2, completed.returncode)
        self.assertIn("--print-commands needs --cache-root", completed.stderr)

    def test_attempts_to_terminate_every_shard_when_one_cleanup_fails(self):
        runner = load_runner_module()
        shards = [
            runner.Shard(suite, Path(f"{suite}.stdout"), Path(f"{suite}.stderr"))
            for suite in SUITES
        ]
        calls = []

        def terminate(shard):
            calls.append(shard.suite)
            if shard.suite == "Unit":
                raise runner.RunnerRefusal("simulated termination failure")

        with mock.patch.object(runner, "terminate_shard", side_effect=terminate):
            with self.assertRaisesRegex(runner.RunnerRefusal, "simulated termination failure"):
                runner.terminate_shards(shards)

        self.assertEqual(list(SUITES), calls)
        self.assertTrue(all(shard.exit_code == runner.TIMEOUT_EXIT for shard in shards))


def process_exists(process_id: int) -> bool:
    try:
        os.kill(process_id, 0)
    except ProcessLookupError:
        return False
    return True


if __name__ == "__main__":
    unittest.main()
