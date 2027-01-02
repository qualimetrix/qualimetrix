# Console decisions

**Keep Check, CheckReport and CheckScope separate.** Command execution,
report assembly and input selection change independently. Combining them
would also change coupling for their clients. Keep Snapshot/Query and Reach
mutually dependent: reach questions share query answers and text rendering.

**Keep the three-type floor for namespace coupling.** Small composition
namespaces often contain a single adapter. Their CBO, distance and instability
remain measurable but outside the ratchet; inspect them directly on moves.

Rules in force, each with its reason and the alternatives already rejected.
Rewrite an entry in place when the decision changes; history is in Git.

## How a run ends

**The kind of failure decides the exit code, not the command that met it.** 3
means that the input, the configuration or the environment must change; 4 means an
incomplete analysis or a main process out of memory; 5 means a defect in qmx.
Commands used to choose for themselves, and one bad option had several codes.
Codes 0, 1 and 2 stay with each command and describe its answer.

**A `TypeError` that reaches a command stays a defect.** Refuse a bad value before
typed code sees it. Catching the error and reporting it as bad input was rejected:
it hides our bug behind a message that blames the user.

**A plain `InvalidArgumentException` exits 3 only as a fallback.** Value objects
throw the same class for our own mistakes, so the fallback can blame the user
wrongly. New code throws a typed refusal such as `ConfigurationRefusal`. Once an
answer has started, such an exception is reported as a defect.

**Quiet output hides progress and status, never an answer or the reason a run
failed.** Making `-q` mean "exit code only" was rejected: code 3 does not say
which key is wrong, so a quiet CI job would have to be run again. `--silent` acts
as `-q`. Whoever wants the code alone redirects the output.

**An incomplete analysis still gives a report, but no baseline and no export.**
`check`, `directives` and `baseline:explain` print what they have in the chosen format, mark it
incomplete and exit 4 before any verdict on findings. Baseline writers
and `snapshot:export` write nothing, and `--force` does not change
that: a file made from partial evidence is later read as the whole truth. A
snapshot records what is missing and is saved.

**A namespace explanation follows one execution.** A silent channel can mean
a failed gate, a low value, selection or suppression. Reading configuration
again cannot distinguish these. Keep Finding's decision beside projection
removals and Baseline's comparison. If a sibling failed, even a measured
breach can change: withhold severity, disposition and next threshold.

## One answer per stream

**Buffer a snapshot batch as rendered answers.** Publishing each answer as
it arrives would leave a partial result on a late failure. Keeping every
decoded result would retain large PHP arrays and re-encoding the combined
document could round metric values under the caller's precision settings.

**A structured answer stays alone on its stream.** For a JSON format the error
replaces the answer on stdout, but only while nothing was written there. A later
failure may go to stderr only. If both streams lead to the same file or pipe,
`check`, `directives`, `baseline:explain`, `architecture:test-policy` and the snapshot commands hold back
diagnostics around a structured answer, because a mixed document cannot be
parsed. The price is that a late failure can leave nothing but its exit code. A
terminal receives both, since a person can tell them apart.

**A stream that leads to an input file is not written.** Input and stream are
compared by device and inode, because a shell redirection has no name to compare.
If the search for inputs is interrupted, a regular file is treated as an input
unless qmx can rule that out. Accepted limits: the shell can empty the file before
PHP starts, and an input is protected only after qmx has found it.

**`check` writes the profile before the report.** If the export fails, the run
ends as one refusal and no report appears. The reverse order put an error after a
finished report. Accepted: the profile does not include writing the report, and an
exported profile stays when the report then fails.

**All writers of one run share one concrete `InvocationChannels`.** Two presenters
informed by callbacks were rejected: one could detach and miss the decision. An
interface for each reader would hide that they need the same object. The coupling distance of
`Publication` in the baseline comes from this choice.

**The out-of-memory message is best effort.** It needs its handler to be
registered, and a shutdown function of other code can replace the error first.
Files already published are not taken back.

**A report, profile, log or baseline is never written over a file the run
reads.** Targets are compared with the configuration files, `composer.json` and
the selected sources by file identity, before a target is opened for writing.
Comparing paths was rejected: a link leads to the same file under another name.
Accepted limit: a file without a usable identity is not guarded. The baseline
commands may replace only the baseline they were given.

**Interrupt cleanup is installed only when nobody else handles the signals.** An
existing SIGINT or SIGTERM handler, or any signal callback in the event loop, keeps
its place; the run continues, and an interrupt may then leave a private temporary
file. The guard uses native handlers. A watcher in the event loop was rejected
because it can wait until the workers finish.
The guard records signals during registration. Its owner calls `activate()`
inside the protected operation so an exception cannot escape before the
owner can restore the handlers. Temporary cleanup defers exceptions while
retaining the signal and any independent failure to remove a file.

**Use cooperative cancellation while a worker pool owns the event loop.**
Throwing from the signal handler during a poll can strand suspended IPC
operations and change the process status during teardown. The installed guard
latches the first signal, cancels the scoped operation and checks the latch
again before ordinary execution resumes.

## Pre-commit hook

**The installed hook is a regular file that names the binary which installed it.**
A symbolic link was rejected: it cannot point into a phar, and it breaks when
Composer replaces the package.

**A link that leads nowhere still counts as a hook.** Earlier releases installed
such links. Installing over one needs `--force`. Uninstall refuses, because
without content nothing proves whose hook it was; guessing from the old target
path was rejected.

**`hook:status` compares the template, not the whole file.** It reports a hook
from an older template as outdated and still exits 0. Local edits are not
detected.
