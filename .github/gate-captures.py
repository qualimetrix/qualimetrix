"""Run the two complementary Gate selections in one isolated Linux CI job."""
import os
from pathlib import Path
import re
import runpy
import secrets
import select
import shutil
import signal
import subprocess
import sys
import tempfile
import threading
import xml.etree.ElementTree as ET

ROOT = Path.cwd().resolve()
PATTERN = r"/^QmxFindingGate\\Tests\\(RankingCheckTest|CaseOutcomeCheckTest|GateTest|SyntheticTreeTest)::/"
SELECTIONS = ("--filter", "--exclude-filter")
GATE = ("composer", "check:gate", "--")


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def git(root, *args):
    return subprocess.check_output(["git", *args], cwd=root, text=True, stderr=subprocess.PIPE).strip()


def verify_checkout(root):
    require((root / ".git").is_dir(), "A standalone checkout is required")
    for path in root.rglob("*"):
        if path.is_symlink():
            require(path.resolve().is_relative_to(root), "Symlink leaves the checkout")
    common = git(root, "rev-parse", "--path-format=absolute", "--git-common-dir")
    require(Path(common).resolve() == root / ".git", "Shared Git state")
    require(not (root / ".git/objects/info/alternates").exists(), "External object store")
    require(git(root, "worktree", "list", "--porcelain").count("worktree ") == 1, "Extra worktree")
    config = git(root, "config", "--local", "--list")
    require(not re.search(r"(?im)^(credential|http\.|include|url\.|core\.worktree)|https?://[^/\n]*@", config),
            "Checkout configuration is unsafe to copy")
    require(not git(root, "status", "--porcelain"), "Unexpected checkout changes")


def verify_report(path, expected):
    root = ET.parse(path).getroot()
    require(root.tag == "testsuites" and len(root) == 1 and root[0].tag == "testsuite",
            "Expected one PHPUnit root suite")
    suite = root[0]
    for group in suite.iter("testsuite"):
        require(all(group.attrib[key] == "0" for key in ("errors", "failures", "skipped")),
                "Unsuccessful PHPUnit suite")
    rows = suite.findall(".//testcase")
    seen = [r.attrib["class"] + "::" + r.attrib["name"].replace(" with data set ", "", 1) for r in rows]
    require(sorted(seen) == sorted(expected), "Executed tests differ from discovery")
    require(int(suite.attrib["tests"]) == len(rows) and all(len(r) == 0 for r in rows),
            "Missing, unsuccessful or skipped tests")
    require(int(suite.attrib["assertions"]) == sum(int(r.attrib["assertions"]) for r in rows),
            "Incomplete assertion counts")


def run(scratch):
    parse = runpy.run_path(str(ROOT / "scripts/phpunit-aggregate.py"))["parse_test_ids"]

    def discover(args, root, env, label):
        result = subprocess.run([*args, "--list-tests"], cwd=root, env=env, stdin=subprocess.DEVNULL,
                                stdout=subprocess.PIPE, text=True)
        try:
            result.check_returncode()
            return parse(result.stdout.replace("\nAvailable test:\n", "\nAvailable tests:\n"), label)
        except Exception:
            print(result.stdout, flush=True)
            raise

    verify_checkout(ROOT)
    expected = discover(GATE, ROOT, None, "Gate")
    jobs = []
    for index, option in enumerate(SELECTIONS):
        work = scratch / str(index)
        work.mkdir()
        root = work / "repo"
        shutil.copytree(ROOT, root, symlinks=True)
        verify_checkout(root)
        env = dict(os.environ)
        for key in ("HOME", "TMPDIR", "XDG_CACHE_HOME", "COMPOSER_HOME"):
            (work / key).mkdir()
            env[key] = str(work / key)
        args = [*GATE, option, PATTERN, "--cache-directory=" + str(work / "cache")]
        tests = discover(args, root, env, option)
        jobs.append((work, args, env, tests))
    require(sorted(expected) == sorted(t for _, _, _, tests in jobs for t in tests), "Invalid Gate partition")

    processes = []
    for work, args, env, tests in jobs:
        print(f"{args[3]}: {len(tests)} cases", flush=True)
        with (work / "stdout").open("wb") as stdout, (work / "stderr").open("wb") as stderr:
            processes.append(subprocess.Popen(
                [*args, "--fail-on-skipped", "--fail-on-incomplete", "--log-junit=" + str(work / "result.xml")],
                cwd=work / "repo", env=env, stdin=subprocess.DEVNULL, stdout=stdout, stderr=stderr))

    codes = [p.wait() for p in processes]
    require(not any(codes), f"Gate exit codes: {codes}")
    for work, _, _, tests in jobs:
        verify_report(work / "result.xml", tests)
        verify_checkout(work / "repo")
        require(not any((work / "TMPDIR").iterdir()), "Gate left temporary files")


def identity(pid):
    return Path(f"/proc/{pid}/stat").read_text().rsplit(")", 1)[1].split()[19]


def service(pid, start, scratch):
    # The observer closes stdin on cancellation. Its death also makes the
    # pidfd readable. Exiting the service stops even detached Gate sessions.
    handle = os.pidfd_open(int(pid))
    require(identity(pid) == start, "Observer changed")

    def watch():
        select.select([handle, 0], [], [])
        os._exit(125)
    threading.Thread(target=watch, daemon=True).start()
    group = Path("/sys/fs/cgroup") / Path("/proc/self/cgroup").read_text().strip().split("::/")[1]
    (Path(scratch) / "cgroup").write_text(str(group))
    require(int((group / "memory.max").read_text()) == 4 * 1024**3, "Missing memory limit")
    quota, period = map(int, (group / "cpu.max").read_text().split())
    require(quota == period * 4, "Missing CPU limit")
    run(Path(scratch))
    require((group / "cgroup.procs").read_text().split() == [str(os.getpid())], "Surviving Gate processes")


def replay(scratch):
    for index, option in enumerate(SELECTIONS):
        for stream in ("stdout", "stderr"):
            path = scratch / str(index) / stream
            if path.exists():
                print(f"\nGate {option} {stream}", flush=True)
                with path.open("rb") as source:
                    shutil.copyfileobj(source, sys.stdout.buffer)


def main():
    unit = "qmx-gate-" + secrets.token_hex(12)
    os.environ["XDG_RUNTIME_DIR"] = f"/run/user/{os.getuid()}"
    pid = os.getpid()
    scratch = Path(tempfile.mkdtemp()).resolve()
    reader, writer = os.pipe()
    cancelled = None

    def cancel(signum, frame):
        nonlocal cancelled
        if cancelled is None:
            cancelled = signum
            signal.alarm(12)
            os.close(writer)

    for sig in (signal.SIGINT, signal.SIGTERM):
        signal.signal(sig, cancel)

    marker = secrets.token_hex(24)
    print(f"::stop-commands::{marker}", flush=True)
    launcher = subprocess.Popen([
        "systemd-run", "--user", "--wait", "--pipe", "--collect", "--unit=" + unit,
        "--working-directory=" + str(ROOT), "-p", "KillMode=control-group", "-p", "TimeoutStopSec=3s",
        "-p", "RuntimeMaxSec=1440", "-p", "CPUQuota=400%", "-p", "MemoryMax=4G",
        "/usr/bin/env", "-i", "PATH=" + os.environ["PATH"], "HOME=" + str(Path.home()), "LANG=C.UTF-8",
        "CI=true", sys.executable, "-I", str(Path(__file__).resolve()), str(pid), identity(pid), str(scratch),
    ], stdin=reader, start_new_session=True)
    os.close(reader)
    code = launcher.wait()
    replay(scratch)
    print(f"\n::{marker}::", flush=True)
    state = subprocess.check_output(["systemctl", "--user", "list-units", "--all", "--plain", "--no-legend",
                                      unit + ".service"], text=True, timeout=5)
    require(not state.strip(), "Could not verify Gate shutdown")
    record = scratch / "cgroup"
    if record.exists():
        group = Path(record.read_text())
        require(not group.exists() or "populated 0" in (group / "cgroup.events").read_text(),
                "Gate cgroup is still populated")
    shutil.rmtree(scratch)
    return 128 + cancelled if cancelled else code


if __name__ == "__main__":
    if len(sys.argv) == 1:
        sys.exit(main())
    service(*sys.argv[1:])
